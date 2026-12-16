<script setup lang="ts">
import ConnectionBanner from '@/components/staf/ConnectionBanner.vue';
import GuestProfile, { type Choice, type Profile } from '@/components/staf/GuestProfile.vue';
import ManagerPin from '@/components/staf/ManagerPin.vue';
import OccupiedTables, { type Occupied, type OccupiedBill } from '@/components/staf/OccupiedTables.vue';
import { useAlertSound } from '@/composables/useAlertSound';
import { useLiveScreen } from '@/composables/useLiveScreen';
import StaffLayout from '@/layouts/StaffLayout.vue';
import { MAX_QTY, missingChoices, unitPrice, type MenuDish } from '@/lib/guestCart';
import { type ShiftStatus } from '@/types/shift';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

type Line = { id: number; name: string; qty: number; options: string[]; note: string | null; unit: number };
type Guest = Profile & { name: string; phone: string | null; visits: number };
type Waiting = {
    id: number;
    revision: number;
    revised: boolean;
    table: string;
    placed_at: string;
    time: string;
    total: number;
    customer: Guest | null;
    bills: OccupiedBill[];
    lines: Line[];
};
type Recent = {
    id: number;
    table: string;
    status: 'confirmed' | 'rejected' | 'cancelled';
    decided_by: string | null;
    time: string;
    reason: string | null;
    total: number;
    summary: string;
    out: number;
    served: number;
    dishes: number;
    kitchen_cancelled: string[];
    billed: { id: number; name: string; qty: number; kitchen: boolean }[];
    tickets: boolean | null;
    customer: Guest | null;
};

const props = defineProps<{
    outlet: string;
    staff: string;
    ordering: boolean;
    reasons: string[];
    profileChoices: { age_groups: Choice[]; genders: Choice[]; types: Choice[] };
    voidReasons: string[];
    kitchenReasons: string[];
    managers: { id: number; name: string }[];
    waiting: Waiting[];
    recent: Recent[];
    occupied: Occupied[];
    freeTables: { id: number; label: string }[];
    readyCount: number;
    printerProblems: string[];
    shift: ShiftStatus;
    dishes: MenuDish[];
    menu: { id: number; name: string; items: { id: number; name: string; sold_out: boolean; unavailable: boolean }[] }[];
}>();

const tab = ref<'baru' | 'selesai' | 'meja' | 'habis'>('baru');
// A table in use: the order joins its bill unless the waiter splits it off for guests paying apart.
const bills = reactive<Record<number, string>>({});
const billOf = (o: Waiting) => bills[o.id] ?? 'gabung';
const STATUS: Record<Recent['status'], string> = { confirmed: 'Dikonfirmasi', rejected: 'Ditolak', cancelled: 'Dibatalkan tamu' };
const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');
const soldOutCount = computed(() => props.menu.reduce((n, c) => n + c.items.filter((i) => i.sold_out).length, 0));

const { soundOn, vibrateOn, canVibrate, enable, ring: beep, alarm, toggleVibrate } = useAlertSound(880);
let wakeLock: { release: () => Promise<void> } | null = null;
// Browsers only play sound after a tap; the same tap keeps the screen awake.
const enableSound = async () => {
    await enable();
    try {
        wakeLock =
            (await (navigator as unknown as { wakeLock?: { request: (t: string) => Promise<{ release: () => Promise<void> }> } }).wakeLock?.request(
                'screen',
            )) ?? null;
    } catch {
        /* the screen may dim; orders still arrive */
    }
};

// New orders arrive without a reload; a loud sound, a buzz and the tab title tell staff across the counter. A screen
// that stopped refreshing says so with a red banner and, once sound is on, an alarm every half minute.
const { stale, since } = useLiveScreen(4000, ['waiting', 'recent', 'occupied', 'freeTables', 'readyCount', 'printerProblems', 'shift'], {
    onStale: alarm,
});

let known = new Set(props.waiting.map((o) => o.id));
watch(
    () => props.waiting,
    (list) => {
        const fresh = list.filter((o) => !known.has(o.id));
        known = new Set(list.map((o) => o.id));
        if (fresh.length) {
            beep();
        }
    },
);
watch(
    [() => props.waiting.length, stale],
    ([n, off]) => (document.title = (off ? '⚠ ' : '') + (n ? `(${n}) Pesanan baru - Service station` : 'Service station')),
    { immediate: true },
);

// Minutes each order has waited, refreshed every half minute.
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 30000)));
onBeforeUnmount(() => {
    clearInterval(clock);
    wakeLock?.release().catch(() => {});
});
const waited = (o: Waiting) => Math.max(0, Math.floor((now.value - new Date(o.placed_at).getTime()) / 60000));

// Portions changed after checking with the guest, per order and line; kept while the list refreshes.
const edits = reactive<Record<number, Record<number, number>>>({});
const qtyOf = (o: Waiting, l: Line) => edits[o.id]?.[l.id] ?? l.qty;
const setQty = (o: Waiting, l: Line, qty: number) => {
    edits[o.id] = { ...(edits[o.id] ?? {}), [l.id]: Math.max(0, Math.min(MAX_QTY, qty)) };
};

// Dishes the waiter adds at the table before confirming; priced again by the server from the menu.
type Added = { key: number; item_id: number; name: string; option_ids: number[]; options: string[]; note: string; unit: number; qty: number };
const added = reactive<Record<number, Added[]>>({});
let addedKey = 0;
const addedOf = (o: Waiting) => added[o.id] ?? [];
const setAddedQty = (o: Waiting, a: Added, qty: number) => {
    added[o.id] =
        qty <= 0 ? addedOf(o).filter((x) => x.key !== a.key) : addedOf(o).map((x) => (x.key === a.key ? { ...x, qty: Math.min(MAX_QTY, qty) } : x));
};

const changed = (o: Waiting) => o.lines.some((l) => qtyOf(o, l) !== l.qty) || addedOf(o).length > 0;
const totalOf = (o: Waiting) => o.lines.reduce((sum, l) => sum + l.unit * qtyOf(o, l), 0) + addedOf(o).reduce((sum, a) => sum + a.unit * a.qty, 0);
const empty = (o: Waiting) => o.lines.every((l) => qtyOf(o, l) === 0) && !addedOf(o).length;

// The dish picker of one order.
const picking = ref<number | null>(null);
const search = ref('');
const pickDish = ref<MenuDish | null>(null);
const pickOptions = ref<number[]>([]);
const pickNote = ref('');
const pickQty = ref(1);
const found = computed(() => {
    const q = search.value.trim().toLowerCase();
    return (q ? props.dishes.filter((d) => d.name.toLowerCase().includes(q)) : props.dishes).slice(0, 12);
});
const startPick = (o: Waiting) => {
    picking.value = o.id;
    search.value = '';
    pickDish.value = null;
};
const choose = (d: MenuDish) => {
    pickDish.value = d;
    pickOptions.value = [];
    pickNote.value = '';
    pickQty.value = 1;
};
const togglePick = (multiple: boolean, values: { id: number }[], id: number) => {
    const others = multiple ? pickOptions.value : pickOptions.value.filter((v) => !values.some((x) => x.id === v));
    pickOptions.value = pickOptions.value.includes(id) ? pickOptions.value.filter((v) => v !== id) : [...others, id];
};
const pickMissing = computed(() => (pickDish.value ? missingChoices(pickDish.value, pickOptions.value) : []));
const addPicked = (o: Waiting) => {
    const d = pickDish.value;
    if (!d || pickMissing.value.length) return;
    const names = d.options
        .flatMap((g) => g.values)
        .filter((v) => pickOptions.value.includes(v.id))
        .map((v) => v.name);
    added[o.id] = [
        ...addedOf(o),
        {
            key: ++addedKey,
            item_id: d.id,
            name: d.name,
            option_ids: [...pickOptions.value],
            options: names,
            note: pickNote.value.trim(),
            unit: unitPrice(d, pickOptions.value),
            qty: pickQty.value,
        },
    ];
    picking.value = null;
    pickDish.value = null;
};

// What the guest told the waiter at the table, on dishes the guest left without a note.
const notes = reactive<Record<number, Record<number, string>>>({});
const noteOf = (o: Waiting, l: Line) => (notes[o.id] ??= {})[l.id] ?? '';
const setNote = (o: Waiting, l: Line, text: string) => ((notes[o.id] ??= {})[l.id] = text);

// The guest changed an order from their phone: what the waiter had changed on the old version no longer applies.
const seenRevision: Record<number, number> = Object.fromEntries(props.waiting.map((o) => [o.id, o.revision]));
watch(
    () => props.waiting,
    (list) => {
        for (const o of list) {
            if (seenRevision[o.id] !== undefined && seenRevision[o.id] !== o.revision && (edits[o.id] || added[o.id] || notes[o.id])) {
                delete edits[o.id];
                delete notes[o.id];
                delete added[o.id];
                errors[o.id] = 'Tamu baru saja mengubah pesanan ini. Periksa lagi, lalu konfirmasi.';
            }
            seenRevision[o.id] = o.revision;
        }
    },
);

// The guest's details for CRM, per order; kept while the list refreshes.
const profiles = reactive<Record<number, Profile>>({});
const openProfile = ref<number | null>(null);
const toggleProfile = (o: { id: number; customer: Guest | null }) => {
    if (openProfile.value === o.id || !o.customer) return (openProfile.value = null);
    const g = o.customer;
    profiles[o.id] ??= { age_group: g.age_group, gender: g.gender, customer_type: g.customer_type, notes: g.notes };
    openProfile.value = o.id;
};
const guestLine = (g: Guest) => [g.phone, g.visits ? `${g.visits}× pesan sebelumnya` : 'Tamu baru'].filter(Boolean).join(' · ');

const busy = ref<number | null>(null);
const errors = reactive<Record<number, string>>({});
const done = (id: number) => {
    delete edits[id];
    delete added[id];
    delete notes[id];
    delete bills[id];
    if (picking.value === id) picking.value = null;
    delete profiles[id];
    if (openProfile.value === id) openProfile.value = null;
    delete errors[id];
    if (rejecting.value === id) rejecting.value = null;
};

const confirm = (o: Waiting) => {
    busy.value = o.id;
    const noted = (l: Line) => !l.note && noteOf(o, l).trim() !== '' && qtyOf(o, l) > 0;
    const lines = o.lines
        .filter((l) => qtyOf(o, l) !== l.qty || noted(l))
        .map((l) => ({ id: l.id, qty: qtyOf(o, l), note: noted(l) ? noteOf(o, l).trim() : null }));
    const extra = addedOf(o).map((a) => ({ item_id: a.item_id, qty: a.qty, option_ids: a.option_ids, note: a.note || null }));
    router.post(
        route('staf.orders.confirm', o.id),
        { revision: o.revision, lines, added: extra, bill: o.bills.length ? billOf(o) : null, customer: profiles[o.id] ?? null },
        {
            preserveScroll: true,
            onSuccess: () => done(o.id),
            onError: (e) => (errors[o.id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
            onFinish: () => (busy.value = null),
        },
    );
};

const saveProfile = (o: Recent) => {
    busy.value = o.id;
    router.post(
        route('staf.orders.customer', o.id),
        { customer: profiles[o.id] },
        {
            preserveScroll: true,
            onSuccess: () => done(o.id),
            onError: (e) => (errors[o.id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
            onFinish: () => (busy.value = null),
        },
    );
};

// Refusing: a reason the guest will read.
const rejecting = ref<number | null>(null);
const reason = ref('');
const other = ref('');
const startReject = (o: Waiting) => {
    rejecting.value = o.id;
    reason.value = '';
    other.value = '';
};
const reject = (o: Waiting) => {
    const text = reason.value === 'Lainnya' ? other.value.trim() : reason.value;
    if (!text) {
        errors[o.id] = 'Pilih atau tulis alasan menolak.';
        return;
    }
    busy.value = o.id;
    router.post(
        route('staf.orders.reject', o.id),
        { reason: text },
        {
            preserveScroll: true,
            onSuccess: () => done(o.id),
            onError: (e) => (errors[o.id] = Object.values(e)[0] ?? 'Belum tersimpan. Coba lagi.'),
            onFinish: () => (busy.value = null),
        },
    );
};

// Cancelling a dish already on the bill: the outlet's manager approves with their PIN.
type Billed = Recent['billed'][number];
const voiding = ref<{ table: string; line: Billed } | null>(null);
const voidForm = reactive({ qty: 1, reason: '', other: '', manager_id: null as number | null, pin: '' });
const voidErrors = ref<Record<string, string>>({});
const voidBusy = ref(false);
const startVoid = (table: string, line: Billed) => {
    voiding.value = { table, line };
    Object.assign(voidForm, { qty: 1, reason: '', other: '', manager_id: props.managers.length === 1 ? props.managers[0].id : null, pin: '' });
    voidErrors.value = {};
};
const sendVoid = () => {
    if (!voiding.value) return;
    const reason = voidForm.reason === 'Lainnya' ? voidForm.other.trim() : voidForm.reason;
    voidBusy.value = true;
    router.post(
        route('staf.orders.void', voiding.value.line.id),
        { qty: voidForm.qty, reason, manager_id: voidForm.manager_id, pin: voidForm.pin },
        {
            preserveScroll: true,
            onSuccess: () => (voiding.value = null),
            onError: (e) => {
                voidErrors.value = e;
                voidForm.pin = '';
            },
            onFinish: () => (voidBusy.value = false),
        },
    );
};

// Printed tickets: the order again on the stations' printers, for dishes not served yet, with the manager's PIN.
const reprinting = ref<Recent | null>(null);
const reprintForm = reactive({ manager_id: null as number | null, pin: '' });
const reprintErrors = ref<Record<string, string>>({});
const reprintBusy = ref(false);
const reprint = (o: Recent) => {
    reprinting.value = o;
    Object.assign(reprintForm, { manager_id: props.managers.length === 1 ? props.managers[0].id : null, pin: '' });
    reprintErrors.value = {};
};
const sendReprint = () => {
    if (!reprinting.value) return;
    reprintBusy.value = true;
    router.post(route('staf.orders.reprint', reprinting.value.id), reprintForm, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (reprinting.value = null),
        onError: (e) => {
            reprintErrors.value = e;
            reprintForm.pin = '';
        },
        onFinish: () => (reprintBusy.value = false),
    });
};

const toggleSoldOut = (item: { id: number; sold_out: boolean }) =>
    router.post(route('staf.menu.soldout', item.id), { sold_out: !item.sold_out }, { preserveScroll: true });
</script>

<template>
    <StaffLayout :outlet="outlet" :staff-name="staff" title="Service station" wide>
        <Head title="Service station" />
        <ConnectionBanner v-if="stale" :since="since" what="Pesanan" />

        <div class="bar">
            <div class="chips" role="tablist">
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'baru'" @click="tab = 'baru'">
                    Pesanan baru <b v-if="waiting.length" class="count">{{ waiting.length }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'selesai'" @click="tab = 'selesai'">Sudah diputuskan</button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'meja'" @click="tab = 'meja'">
                    Meja terisi <b v-if="occupied.length" class="count dim">{{ occupied.length }}</b>
                </button>
                <button type="button" class="chip" role="tab" :aria-pressed="tab === 'habis'" @click="tab = 'habis'">
                    Menu habis <b v-if="soldOutCount" class="count dim">{{ soldOutCount }}</b>
                </button>
                <Link :href="route('staf.ready.index')" class="chip ready-link">
                    Siap saji <b v-if="readyCount" class="count">{{ readyCount }}</b>
                </Link>
            </div>
            <button v-if="!soundOn" type="button" class="sound" @click="enableSound">Nyalakan suara</button>
            <span v-else class="sound on">Suara aktif</span>
            <button v-if="canVibrate" type="button" class="sound" :class="{ on: vibrateOn }" @click="toggleVibrate">
                {{ vibrateOn ? 'Getar nyala' : 'Getar mati' }}
            </button>
        </div>

        <p class="shift-line" :class="{ closed: !shift }">
            {{
                shift ? `Shift dibuka ${shift.since} oleh ${shift.by ?? 'kepala outlet'}` : 'Shift belum dibuka. Kepala outlet membukanya di Beranda.'
            }}
        </p>

        <div v-if="printerProblems.length" class="note-fail printer-problems" role="alert">
            <b>Tiket dapur/bar bermasalah</b>
            <span v-for="(p, i) in printerProblems" :key="i">{{ p }}</span>
        </div>

        <p v-if="!ordering" class="note-fail">Pesan dari QR sedang ditutup di back office (Meja & QR). Pesanan baru tidak masuk ke layar ini.</p>

        <!-- Waiting for the service station -->
        <template v-if="tab === 'baru'">
            <p v-if="!waiting.length" class="card hint">Belum ada pesanan baru. Layar ini memeriksa pesanan masuk tiap beberapa detik.</p>
            <div class="grid">
                <article
                    v-for="o in waiting"
                    :key="o.id"
                    class="card order"
                    :class="{ late: waited(o) >= 10, slow: waited(o) >= 5 && waited(o) < 10 }"
                >
                    <header class="order-head">
                        <strong class="table">{{ o.table }}</strong>
                        <span class="age">
                            <b v-if="o.revised" class="revised">Diubah tamu</b>
                            {{ o.time }} · {{ waited(o) ? `${waited(o)} menit` : 'baru saja' }}
                        </span>
                    </header>
                    <div v-if="o.customer" class="guest">
                        <div>
                            <b>{{ o.customer.name }}</b>
                            <small>{{ guestLine(o.customer) }}</small>
                        </div>
                        <button type="button" class="ghost small" @click="toggleProfile(o)">
                            {{ openProfile === o.id ? 'Tutup' : 'Data tamu' }}
                        </button>
                    </div>
                    <GuestProfile v-if="o.customer && openProfile === o.id && profiles[o.id]" v-model="profiles[o.id]" :choices="profileChoices" />
                    <ul class="lines">
                        <li v-for="l in o.lines" :key="l.id" :class="{ removed: qtyOf(o, l) === 0 }">
                            <div class="line-main">
                                <b>{{ l.name }}</b>
                                <small v-if="l.options.length">{{ l.options.join(' · ') }}</small>
                                <small v-if="l.note" class="line-note">“{{ l.note }}”</small>
                                <input
                                    v-else-if="qtyOf(o, l) > 0"
                                    class="waiter-note"
                                    maxlength="200"
                                    placeholder="+ Catatan dari tamu (mis. tanpa es)"
                                    :aria-label="`Catatan ${l.name} untuk ${o.table}`"
                                    :value="noteOf(o, l)"
                                    @input="setNote(o, l, ($event.target as HTMLInputElement).value)"
                                />
                            </div>
                            <div class="stepper" role="group" :aria-label="`Jumlah ${l.name} untuk ${o.table}`">
                                <button type="button" aria-label="Kurangi" :disabled="qtyOf(o, l) === 0" @click="setQty(o, l, qtyOf(o, l) - 1)">
                                    −
                                </button>
                                <span :class="{ edited: qtyOf(o, l) !== l.qty }">{{ qtyOf(o, l) }}</span>
                                <button type="button" aria-label="Tambah" :disabled="qtyOf(o, l) >= MAX_QTY" @click="setQty(o, l, qtyOf(o, l) + 1)">
                                    +
                                </button>
                            </div>
                        </li>
                        <li v-for="a in addedOf(o)" :key="`a${a.key}`" class="added">
                            <div class="line-main">
                                <b>{{ a.name }} <span class="tag">tambahan</span></b>
                                <small v-if="a.options.length">{{ a.options.join(' · ') }}</small>
                                <small v-if="a.note" class="line-note">“{{ a.note }}”</small>
                            </div>
                            <div class="stepper" role="group" :aria-label="`Jumlah ${a.name} untuk ${o.table}`">
                                <button type="button" :aria-label="a.qty === 1 ? `Hapus ${a.name}` : 'Kurangi'" @click="setAddedQty(o, a, a.qty - 1)">
                                    −
                                </button>
                                <span class="edited">{{ a.qty }}</span>
                                <button type="button" aria-label="Tambah" :disabled="a.qty >= MAX_QTY" @click="setAddedQty(o, a, a.qty + 1)">
                                    +
                                </button>
                            </div>
                        </li>
                    </ul>

                    <div v-if="picking === o.id" class="picker">
                        <template v-if="!pickDish">
                            <input v-model="search" class="input" placeholder="Cari menu" :aria-label="`Cari menu untuk ${o.table}`" />
                            <div class="picker-list">
                                <button v-for="d in found" :key="d.id" type="button" class="pick" @click="choose(d)">
                                    <span>{{ d.name }}</span>
                                    <small>{{ rupiah(d.price) }}</small>
                                </button>
                                <p v-if="!found.length" class="hint">Menu tidak ditemukan atau sedang habis.</p>
                            </div>
                            <button type="button" class="ghost small" @click="picking = null">Batal</button>
                        </template>
                        <template v-else>
                            <p class="flabel">{{ pickDish.name }}</p>
                            <div v-for="g in pickDish.options" :key="g.name" class="pick-group">
                                <small>{{ g.name }}{{ g.multiple ? ' (boleh beberapa)' : '' }}</small>
                                <div class="chips">
                                    <button
                                        v-for="v in g.values"
                                        :key="v.id"
                                        type="button"
                                        class="chip"
                                        :aria-pressed="pickOptions.includes(v.id)"
                                        @click="togglePick(g.multiple, g.values, v.id)"
                                    >
                                        {{ v.name }}<template v-if="v.extra"> +{{ rupiah(v.extra) }}</template>
                                    </button>
                                </div>
                            </div>
                            <input v-model="pickNote" class="input" maxlength="200" placeholder="Catatan (boleh kosong)" />
                            <div class="pick-foot">
                                <div class="stepper" role="group" aria-label="Jumlah porsi">
                                    <button type="button" aria-label="Kurangi" :disabled="pickQty <= 1" @click="pickQty--">−</button>
                                    <span>{{ pickQty }}</span>
                                    <button type="button" aria-label="Tambah" :disabled="pickQty >= MAX_QTY" @click="pickQty++">+</button>
                                </div>
                                <button type="button" class="ghost small" @click="pickDish = null">Ganti menu</button>
                                <button type="button" class="btn small" :disabled="pickMissing.length > 0" @click="addPicked(o)">
                                    {{
                                        pickMissing.length
                                            ? `Pilih ${pickMissing.join(', ')}`
                                            : `Tambah · ${rupiah(unitPrice(pickDish, pickOptions) * pickQty)}`
                                    }}
                                </button>
                            </div>
                        </template>
                    </div>
                    <button v-else-if="rejecting !== o.id" type="button" class="ghost small add-dish" @click="startPick(o)">+ Tambah menu</button>

                    <div v-if="o.bills.length" class="bill-pick">
                        <p class="flabel">{{ o.table }} sedang terisi. Tagihan untuk pesanan ini:</p>
                        <div class="chips">
                            <button
                                v-for="b in o.bills"
                                :key="b.id"
                                type="button"
                                class="chip"
                                :aria-pressed="billOf(o) === String(b.id) || (billOf(o) === 'gabung' && b.id === o.bills[0].id)"
                                @click="bills[o.id] = String(b.id)"
                            >
                                Gabung {{ b.label }}<template v-if="b.guests.length"> ({{ b.guests.join(', ') }})</template>
                            </button>
                            <button type="button" class="chip" :aria-pressed="billOf(o) === 'pisah'" @click="bills[o.id] = 'pisah'">
                                Tagihan terpisah
                            </button>
                        </div>
                    </div>

                    <div class="order-total">
                        <span>Total{{ changed(o) ? ' (diubah)' : '' }}</span>
                        <b>{{ rupiah(totalOf(o)) }}</b>
                    </div>

                    <div v-if="rejecting === o.id" class="reject">
                        <p class="flabel">Alasan menolak (dibaca tamu)</p>
                        <div class="chips">
                            <button
                                v-for="r in [...reasons, 'Lainnya']"
                                :key="r"
                                type="button"
                                class="chip"
                                :aria-pressed="reason === r"
                                @click="reason = r"
                            >
                                {{ r }}
                            </button>
                        </div>
                        <input v-if="reason === 'Lainnya'" v-model="other" class="input" maxlength="200" placeholder="Tulis alasannya" />
                    </div>
                    <p v-if="errors[o.id]" class="err" role="alert">{{ errors[o.id] }}</p>

                    <div class="actions">
                        <template v-if="rejecting === o.id">
                            <button type="button" class="ghost" @click="rejecting = null">Batal</button>
                            <button type="button" class="btn bad" :disabled="busy === o.id" @click="reject(o)">Tolak pesanan</button>
                        </template>
                        <template v-else>
                            <button type="button" class="ghost danger" :disabled="busy === o.id" @click="startReject(o)">Tolak</button>
                            <button type="button" class="btn" :disabled="busy === o.id || empty(o)" @click="confirm(o)">
                                {{ changed(o) ? 'Konfirmasi perubahan' : 'Konfirmasi' }}
                            </button>
                        </template>
                    </div>
                </article>
            </div>
        </template>

        <template v-else-if="tab === 'meja'">
            <OccupiedTables :tables="occupied" :free-tables="freeTables" :managers="managers" />
        </template>

        <!-- Decided in the last hours -->
        <template v-else-if="tab === 'selesai'">
            <p v-if="!recent.length" class="card hint">Belum ada pesanan yang diputuskan dalam 3 jam terakhir.</p>
            <ul v-else class="card recent">
                <li v-for="o in recent" :key="o.id">
                    <div class="line-main">
                        <b>{{ o.table }} · {{ o.time }}</b>
                        <small v-if="o.customer">{{ o.customer.name }} · {{ guestLine(o.customer) }}</small>
                        <small>{{ o.summary }}</small>
                        <small v-if="o.status === 'rejected' && o.reason" class="line-note">Alasan: {{ o.reason }}</small>
                        <small v-for="(c, n) in o.kitchen_cancelled" :key="n" class="line-note bad-note">Dibatalkan dapur: {{ c }}</small>
                        <button v-if="o.customer && openProfile !== o.id" type="button" class="void-link" @click="toggleProfile(o)">Data tamu</button>
                        <template v-if="o.customer && openProfile === o.id && profiles[o.id]">
                            <GuestProfile v-model="profiles[o.id]" :choices="profileChoices" />
                            <p v-if="errors[o.id]" class="err" role="alert">{{ errors[o.id] }}</p>
                            <span class="profile-actions">
                                <button type="button" class="ghost small" @click="openProfile = null">Batal</button>
                                <button type="button" class="btn small" :disabled="busy === o.id" @click="saveProfile(o)">Simpan data tamu</button>
                            </span>
                        </template>
                        <span v-if="o.billed.length" class="billed">
                            <button v-for="b in o.billed" :key="b.id" type="button" class="void-link" @click="startVoid(o.table, b)">
                                {{ b.kitchen ? `Batalkan ${b.name}` : `Batalkan ${b.name} di tagihan` }}
                            </button>
                        </span>
                        <button v-if="o.tickets !== null && o.served < o.dishes" type="button" class="void-link" @click="reprint(o)">
                            Cetak ulang tiket
                        </button>
                    </div>
                    <div class="recent-side">
                        <span class="pill" :class="o.status === 'confirmed' ? 'ok' : 'bad'">{{ STATUS[o.status] }}</span>
                        <small>{{ o.decided_by }}</small>
                        <small v-if="o.status === 'confirmed'">{{
                            o.served === o.dishes
                                ? 'semua diantar'
                                : o.tickets !== null
                                  ? `${o.served}/${o.dishes} diantar`
                                  : o.out === o.dishes
                                    ? `semua keluar · ${o.served} diantar`
                                    : `${o.out}/${o.dishes} keluar`
                        }}</small>
                        <small v-if="o.tickets === false" class="ticket-wait">tiket belum tercetak</small>
                    </div>
                </li>
            </ul>
        </template>

        <!-- Sold out today -->
        <template v-else>
            <p class="hint">Menu yang ditandai habis tidak bisa dipesan dari QR sampai tutup hari ini, lalu tersedia lagi sendiri.</p>
            <section v-for="c in menu" :key="c.id" class="card">
                <p class="flabel">{{ c.name }}</p>
                <ul class="soldout">
                    <li v-for="i in c.items" :key="i.id">
                        <span :class="{ out: i.sold_out }">{{ i.name }}</span>
                        <span v-if="i.unavailable" class="chip" title="Dikosongkan kepala outlet">Kosong</span>
                        <button v-else type="button" class="chip" :aria-pressed="i.sold_out" @click="toggleSoldOut(i)">
                            {{ i.sold_out ? 'Habis' : 'Tersedia' }}
                        </button>
                    </li>
                </ul>
            </section>
            <p v-if="!menu.length" class="card hint">Belum ada menu untuk outlet ini.</p>
        </template>

        <div v-if="reprinting" class="sheet-back" @click.self="reprinting = null">
            <div class="card sheet" role="dialog" aria-modal="true" :aria-label="`Cetak ulang tiket ${reprinting.table}`">
                <p class="sheet-title">Cetak ulang tiket {{ reprinting.table }}</p>
                <p class="hint">Menu yang belum diantar dicetak lagi ke dapur/bar, dengan nama manager yang menyetujui.</p>
                <ManagerPin v-model:manager-id="reprintForm.manager_id" v-model:pin="reprintForm.pin" :managers="managers" :errors="reprintErrors" />
                <div class="sheet-actions">
                    <button type="button" class="ghost" @click="reprinting = null">Kembali</button>
                    <button
                        type="button"
                        class="btn"
                        :disabled="reprintBusy || !managers.length || !reprintForm.manager_id || !reprintForm.pin"
                        @click="sendReprint"
                    >
                        Cetak ulang
                    </button>
                </div>
            </div>
        </div>

        <div v-if="voiding" class="sheet-back" @click.self="voiding = null">
            <div class="card sheet" role="dialog" aria-modal="true" :aria-label="`Batalkan ${voiding.line.name} di tagihan`">
                <p class="sheet-title">Batalkan {{ voiding.line.name }}</p>
                <p class="hint">
                    {{ voiding.table }} ·
                    {{ voiding.line.kitchen ? 'sedang dibuat; tiket BATAL dicetak ke dapur/bar.' : 'sudah masuk tagihan kasir.' }}
                    Perlu persetujuan manager; tercatat di laporan pembatalan.
                </p>
                <div class="row">
                    <span class="flabel">Porsi dibatalkan</span>
                    <div class="stepper" role="group" aria-label="Porsi dibatalkan">
                        <button type="button" aria-label="Kurangi" :disabled="voidForm.qty <= 1" @click="voidForm.qty--">−</button>
                        <span>{{ voidForm.qty }}</span>
                        <button type="button" aria-label="Tambah" :disabled="voidForm.qty >= voiding.line.qty" @click="voidForm.qty++">+</button>
                    </div>
                </div>
                <p class="flabel">Alasan</p>
                <div class="chips">
                    <button
                        v-for="r in [...(voiding.line.kitchen ? kitchenReasons : voidReasons), 'Lainnya']"
                        :key="r"
                        type="button"
                        class="chip"
                        :aria-pressed="voidForm.reason === r"
                        @click="voidForm.reason = r"
                    >
                        {{ r }}
                    </button>
                </div>
                <input v-if="voidForm.reason === 'Lainnya'" v-model="voidForm.other" class="input" maxlength="200" placeholder="Tulis alasannya" />
                <p v-if="voidErrors.reason" class="err">{{ voidErrors.reason }}</p>
                <template v-if="managers.length">
                    <label class="field">
                        <span class="flabel">Manager yang menyetujui</span>
                        <select v-model="voidForm.manager_id" class="input">
                            <option :value="null" disabled>Pilih manager</option>
                            <option v-for="m in managers" :key="m.id" :value="m.id">{{ m.name }}</option>
                        </select>
                    </label>
                    <p v-if="voidErrors.manager_id" class="err">{{ voidErrors.manager_id }}</p>
                    <label class="field">
                        <span class="flabel">PIN manager</span>
                        <input v-model="voidForm.pin" class="input" type="password" inputmode="numeric" autocomplete="off" maxlength="12" />
                    </label>
                    <p v-if="voidErrors.pin" class="err" role="alert">{{ voidErrors.pin }}</p>
                </template>
                <p v-else class="note-fail">Belum ada manager (staf peran lead) di outlet ini. Minta back office menambahkannya.</p>
                <div class="sheet-actions">
                    <button type="button" class="ghost" @click="voiding = null">Kembali</button>
                    <button type="button" class="btn bad" :disabled="voidBusy || !managers.length || !voidForm.pin" @click="sendVoid">
                        Batalkan {{ voidForm.qty }} porsi
                    </button>
                </div>
            </div>
        </div>
    </StaffLayout>
</template>

<style scoped>
.shift-line {
    font-size: 13px;
    font-weight: 600;
    color: var(--muted);
    margin: 8px 2px 0;
}
.shift-line.closed {
    color: var(--wait);
}
.bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.count {
    display: inline-grid;
    place-items: center;
    min-width: 22px;
    height: 22px;
    margin-left: 6px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--api);
    color: #fff;
    font-size: 12px;
}
.count.dim {
    background: var(--muted);
}
.sound {
    padding: 9px 14px;
    border-radius: 999px;
    background: var(--bara);
    color: var(--arang);
    font-size: 14px;
    font-weight: 700;
}
.sound.on {
    background: var(--ok-soft);
    color: var(--ok);
}
.grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 14px;
    align-items: start;
}
.order {
    display: grid;
    gap: 10px;
    border-width: 2px;
}
.order.slow {
    border-color: var(--bara);
}
.order.late {
    border-color: var(--bad);
}
.order-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
}
.table {
    font-size: 22px;
}
.age {
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
}
.late .age {
    color: var(--bad);
}
.lines li,
.recent li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.lines li.removed .line-main {
    opacity: 0.45;
    text-decoration: line-through;
}
.line-main {
    display: flex;
    flex: 1;
    min-width: 0;
    flex-direction: column;
}
.line-main small {
    color: var(--muted);
    font-size: 13px;
}
.waiter-note {
    margin-top: 4px;
    padding: 6px 8px;
    border: 1px dashed var(--line);
    border-radius: 8px;
    background: var(--surface);
    color: var(--fg);
    font-size: 13px;
    width: 100%;
}
.line-note {
    font-style: italic;
    color: var(--fg) !important;
}
.stepper {
    display: flex;
    align-items: center;
    border: 1px solid var(--line);
    border-radius: 10px;
}
.stepper button {
    width: 38px;
    height: 38px;
    font-size: 20px;
    color: var(--api);
}
.stepper button:disabled {
    opacity: 0.3;
}
.stepper span {
    min-width: 26px;
    text-align: center;
    font-size: 17px;
    font-weight: 800;
}
.stepper span.edited {
    color: var(--api);
}
.revised {
    margin-right: 6px;
    padding: 2px 6px;
    border-radius: 6px;
    background: #fff3cd;
    color: #7a5200;
    font-size: 12px;
}
.lines li.added .tag {
    margin-left: 4px;
    font-size: 11px;
    font-weight: 600;
    color: #1a7f37;
}
.add-dish {
    align-self: flex-start;
    margin-top: 4px;
}
.picker {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 8px;
    padding: 10px;
    border: 1px dashed currentColor;
    border-radius: 10px;
}
.picker-list {
    display: flex;
    flex-direction: column;
    max-height: 260px;
    overflow-y: auto;
}
.pick {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 4px;
    border-bottom: 1px solid rgb(0 0 0 / 0.08);
    text-align: left;
}
.pick-group {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.pick-foot {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.order-total {
    display: flex;
    justify-content: space-between;
    padding-top: 8px;
    border-top: 1px solid var(--line);
    font-size: 15px;
}
.reject {
    display: grid;
    gap: 8px;
}
.guest {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 10px;
    background: color-mix(in srgb, var(--line) 35%, transparent);
}
.guest div {
    display: grid;
}
.guest small {
    color: var(--muted);
}
.small {
    padding: 6px 10px;
    font-size: 13px;
}
.profile-actions {
    display: flex;
    gap: 8px;
    margin-top: 6px;
}
.actions {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 8px;
}
.ghost {
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 12px 18px;
    font-weight: 700;
    background: var(--surface);
}
.ghost.danger {
    color: var(--bad);
}
.btn.bad {
    background: var(--bad);
}
.recent {
    padding-top: 4px;
    padding-bottom: 4px;
}
.recent li:first-child {
    border-top: 0;
}
.printer-problems {
    display: grid;
    gap: 4px;
}
.ticket-wait {
    color: var(--bad);
    font-weight: 700;
}
.billed {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 12px;
    margin-top: 4px;
}
.void-link {
    font-size: 13px;
    font-weight: 700;
    color: var(--bad);
}
.sheet-back {
    position: fixed;
    inset: 0;
    z-index: 30;
    display: grid;
    place-items: center;
    padding: 16px;
    background: rgb(0 0 0 / 0.45);
}
.sheet {
    display: grid;
    gap: 10px;
    width: 100%;
    max-width: 460px;
}
.sheet-title {
    font-size: 19px;
    font-weight: 800;
}
.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.sheet-actions {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: 8px;
}
.bad-note {
    color: var(--bad) !important;
}
.recent-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 4px;
}
.recent-side small {
    color: var(--muted);
}
.soldout li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--line);
}
.soldout li:first-child {
    border-top: 0;
}
.soldout .out {
    color: var(--muted);
    text-decoration: line-through;
}
.soldout .chip[aria-pressed='true'] {
    background: var(--bad);
    border-color: var(--bad);
    color: #fff;
}
</style>
