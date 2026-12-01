<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/** Back office home, "Hari ini" (layout D): every outlet at a glance, then what needs attention. */

type Tone = 'ok' | 'wait' | 'bad';

type Card = {
    id: number;
    name: string;
    brand: string | null;
    held: number;
    failed: number;
    waste_today: number;
    waste_week: number;
    count: { key: Tone; label: string };
    /** The largest flagged difference of this week's approved count, e.g. "Selisih Tenderloin −2,1 kg". */
    count_flag: string | null;
    deliveries: { done: number; due: number; late: number };
    /** Dishes cancelled in the kitchen or at the cashier today; unapproved = deleted straight in the Odoo cashier. */
    cancelled: { qty: number; value: number; unapproved: number };
    alert: boolean;
};

type Attention = {
    kind: 'failed' | 'held' | 'late' | 'difference';
    id: string;
    outlet: string | null;
    title: string;
    value?: number | null;
    when?: string;
    detail?: string;
    note?: string | null;
    error?: string | null;
};

const props = defineProps<{
    date: string;
    outlets: Card[];
    attention: Attention[];
    thresholds: { photo: number; approval: number };
    canDecide: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Hari ini', href: '/dashboard' }];

const page = usePage<SharedData & { errors: Record<string, string> }>();
const notice = computed(() => page.props.flash?.notice);

// Staff keep recording all day; refresh the figures without a reload.
usePoll(60_000, { only: ['date', 'outlets', 'attention', 'heldCount'] });

const rupiah = (n: number) => (n < 0 ? '−Rp ' : 'Rp ') + Math.abs(n).toLocaleString('id-ID');

const tone: Record<Tone | 'muted', string> = {
    ok: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-300',
    wait: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-300',
    bad: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
    muted: 'bg-muted text-muted-foreground',
};

const kinds: Record<Attention['kind'], { label: string; class: string }> = {
    failed: { label: 'Gagal ke Odoo', class: 'text-red-700 dark:text-red-300' },
    held: { label: 'Menunggu keputusan', class: 'text-amber-800 dark:text-amber-300' },
    late: { label: 'Kiriman terlambat', class: 'text-red-700 dark:text-red-300' },
    difference: { label: 'Beda dari pesanan', class: 'text-amber-800 dark:text-amber-300' },
};

/** Today's waste against the approval threshold: amber above the photo threshold, red above approval. */
function wasteBar(value: number) {
    const { photo, approval } = props.thresholds;
    return {
        width: `${Math.min(100, Math.round((value / approval) * 100))}%`,
        class: value > approval ? 'bg-red-500' : value > photo ? 'bg-amber-500' : 'bg-emerald-500',
    };
}

function pills(c: Card): { label: string; tone: Tone | 'muted' }[] {
    const d = c.deliveries;
    return [
        { label: c.count.label, tone: c.count.key },
        ...(c.count_flag ? [{ label: c.count_flag, tone: 'bad' as const }] : []),
        d.due
            ? { label: `Kiriman ${d.done}/${d.due}`, tone: d.done >= d.due ? ('ok' as const) : ('wait' as const) }
            : { label: 'Tidak ada kiriman', tone: 'muted' as const },
        ...(d.late ? [{ label: `${d.late} kiriman terlambat`, tone: 'bad' as const }] : []),
        ...(c.failed ? [{ label: `${c.failed} gagal ke Odoo`, tone: 'bad' as const }] : []),
        ...(c.cancelled.qty
            ? [{ label: `Batal ${c.cancelled.qty} porsi · Rp${c.cancelled.value.toLocaleString('id-ID')}`, tone: 'wait' as const }]
            : []),
        ...(c.cancelled.unapproved ? [{ label: `${c.cancelled.unapproved} dihapus di kasir tanpa persetujuan`, tone: 'bad' as const }] : []),
    ];
}

const retrying = ref<string | null>(null);

function retry(a: Attention) {
    retrying.value = a.id;
    router.post(route('submissions.retry', a.id), {}, { preserveScroll: true, onFinish: () => (retrying.value = null) });
}
</script>

<template>
    <Head title="Hari ini" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4">
            <div>
                <h1 class="text-xl font-semibold">{{ date }}</h1>
                <p class="text-sm text-muted-foreground">Kondisi semua outlet. Kartu bergaris merah butuh perhatian.</p>
            </div>

            <p v-if="notice" class="rounded-lg bg-muted px-3 py-2 text-sm">{{ notice }}</p>
            <InputError :message="page.props.errors?.submission" />

            <div v-if="!outlets.length" class="rounded-xl border p-10 text-center text-sm text-muted-foreground">
                Belum ada outlet. Outlet dibuat lewat perintah server <code>koki:siapkan</code>.
            </div>

            <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <article
                    v-for="c in outlets"
                    :key="c.id"
                    class="grid content-start gap-4 rounded-xl border p-4"
                    :class="{ 'border-red-400 ring-1 ring-red-400 dark:border-red-700 dark:ring-red-700': c.alert }"
                >
                    <!-- The pill moves under the name when the card is narrow, instead of squeezing it. -->
                    <header class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                        <div>
                            <h2 class="font-semibold">{{ c.name }}</h2>
                            <p v-if="c.brand" class="text-xs text-muted-foreground">{{ c.brand }}</p>
                        </div>
                        <span
                            class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="c.held ? tone[c.held > 1 ? 'bad' : 'wait'] : tone.ok"
                        >
                            {{ c.held ? `${c.held} perlu keputusan` : 'Normal' }}
                        </span>
                    </header>

                    <dl class="grid grid-cols-2 gap-3">
                        <div class="grid gap-1">
                            <dt class="text-xs text-muted-foreground">Waste hari ini</dt>
                            <dd
                                class="text-lg font-semibold tabular-nums"
                                :class="{ 'text-red-700 dark:text-red-300': c.waste_today > thresholds.approval }"
                            >
                                {{ rupiah(c.waste_today) }}
                            </dd>
                            <div class="h-1.5 overflow-hidden rounded-full bg-muted" aria-hidden="true">
                                <i
                                    class="block h-full rounded-full"
                                    :class="wasteBar(c.waste_today).class"
                                    :style="{ width: wasteBar(c.waste_today).width }"
                                />
                            </div>
                        </div>
                        <div class="grid content-start gap-1">
                            <dt class="text-xs text-muted-foreground">Waste minggu ini</dt>
                            <dd class="text-lg font-semibold tabular-nums">{{ rupiah(c.waste_week) }}</dd>
                        </div>
                        <div class="col-span-2 grid gap-0.5 rounded-lg bg-muted/50 px-3 py-2">
                            <dt class="text-xs text-muted-foreground">Food cost minggu ini</dt>
                            <dd class="text-sm text-muted-foreground">Belum tersedia: butuh resep dan penjualan POS di Odoo.</dd>
                        </div>
                    </dl>

                    <footer class="flex flex-wrap gap-1.5">
                        <span v-for="p in pills(c)" :key="p.label" class="rounded-full px-2 py-0.5 text-xs font-medium" :class="tone[p.tone]">
                            {{ p.label }}
                        </span>
                    </footer>
                </article>
            </div>

            <section class="grid gap-2" aria-labelledby="perhatian">
                <h2 id="perhatian" class="font-semibold">Perlu perhatian</h2>
                <div v-if="!attention.length" class="rounded-xl border p-6 text-center text-sm text-muted-foreground">Semua sudah ditangani.</div>
                <ul v-else class="divide-y rounded-xl border">
                    <li
                        v-for="a in attention"
                        :key="`${a.kind}-${a.id}`"
                        class="grid gap-2 p-4 sm:grid-cols-[9rem_minmax(0,1fr)_auto] sm:items-start sm:gap-4"
                    >
                        <span class="text-sm font-medium">{{ a.outlet }}</span>
                        <div class="grid min-w-0 gap-0.5">
                            <span class="text-xs font-semibold" :class="kinds[a.kind].class">{{ kinds[a.kind].label }}</span>
                            <span class="font-medium">
                                {{ a.title
                                }}<template v-if="a.value != null">
                                    · <span class="whitespace-nowrap tabular-nums">{{ rupiah(a.value) }}</span></template
                                >
                            </span>
                            <span v-if="a.detail" class="text-sm">{{ a.detail }}</span>
                            <span v-if="a.note" class="text-sm text-muted-foreground">{{ a.note }}</span>
                            <span v-if="a.when" class="text-xs text-muted-foreground">{{ a.when }}</span>
                            <details v-if="a.error" class="text-xs text-muted-foreground">
                                <summary class="cursor-pointer">Pesan dari Odoo</summary>
                                <p class="mt-1 whitespace-pre-wrap break-words">{{ a.error }}</p>
                            </details>
                        </div>
                        <div v-if="canDecide && (a.kind === 'failed' || a.kind === 'held')">
                            <Button v-if="a.kind === 'failed'" size="sm" :disabled="retrying === a.id" @click="retry(a)">
                                {{ retrying === a.id ? 'Mengirim…' : 'Kirim ulang' }}
                            </Button>
                            <Button v-else size="sm" variant="outline" as-child>
                                <Link :href="route('approvals.index', { pilih: a.id })">Buka</Link>
                            </Button>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </AppLayout>
</template>
