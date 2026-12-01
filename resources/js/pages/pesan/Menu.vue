<script setup lang="ts">
import CustomerLayout from '@/layouts/CustomerLayout.vue';
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';

type Option = { name: string; multiple: boolean; values: { id: number; name: string; extra: number }[] };
type Item = { id: number; name: string; price: number; options: Option[] };

const props = defineProps<{
    outlet: { name: string; brand: string | null; tax_included: boolean };
    table: string;
    categories: { id: number; name: string; items: Item[] }[];
}>();

const rupiah = (n: number) => 'Rp ' + n.toLocaleString('id-ID');
const open = ref<Item | null>(null);
const active = ref<number | null>(props.categories[0]?.id ?? null);

const jump = (id: number) => {
    active.value = id;
    document.getElementById(`kategori-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};
</script>

<template>
    <Head :title="`Menu ${outlet.name}`" />
    <CustomerLayout :title="outlet.name" :subtitle="table">
        <nav v-if="categories.length > 1" class="chips" aria-label="Kategori">
            <button
                v-for="c in categories"
                :key="c.id"
                type="button"
                class="chip"
                :class="{ on: active === c.id }"
                :aria-current="active === c.id ? 'true' : undefined"
                @click="jump(c.id)"
            >
                {{ c.name }}
            </button>
        </nav>

        <section v-for="c in categories" :id="`kategori-${c.id}`" :key="c.id" class="cat">
            <h2>{{ c.name }}</h2>
            <ul>
                <li v-for="i in c.items" :key="i.id">
                    <button type="button" class="item" :disabled="!i.options.length" @click="open = i">
                        <span class="name">{{ i.name }}</span>
                        <span class="price">{{ rupiah(i.price) }}</span>
                        <span v-if="i.options.length" class="more">Pilihan: {{ i.options.map((o) => o.name).join(', ') }}</span>
                    </button>
                </li>
            </ul>
        </section>

        <p v-if="!categories.length" class="empty">Menu belum tersedia. Silakan minta bantuan pelayan.</p>
        <p class="tax">Harga {{ outlet.tax_included ? 'sudah' : 'belum' }} termasuk pajak.</p>

        <template #foot>Pemesanan dari meja segera tersedia. Untuk sekarang, panggil pelayan untuk memesan.</template>

        <div v-if="open" class="sheet-back" @click.self="open = null">
            <div class="sheet" role="dialog" :aria-label="open.name">
                <div class="sheet-head">
                    <strong>{{ open.name }}</strong>
                    <span>{{ rupiah(open.price) }}</span>
                </div>
                <div v-for="o in open.options" :key="o.name" class="opt">
                    <p class="opt-name">{{ o.name }}</p>
                    <ul>
                        <li v-for="v in o.values" :key="v.id">
                            <span>{{ v.name }}</span>
                            <span v-if="v.extra" class="extra">+{{ rupiah(v.extra) }}</span>
                        </li>
                    </ul>
                </div>
                <button type="button" class="close" @click="open = null">Tutup</button>
            </div>
        </div>
    </CustomerLayout>
</template>

<style scoped>
.chips {
    position: sticky;
    top: 56px;
    z-index: 5;
    display: flex;
    gap: 8px;
    overflow-x: auto;
    margin: 0 -16px;
    padding: 12px 16px;
    background: var(--bg);
    scrollbar-width: none;
}
.chip {
    flex: none;
    padding: 6px 14px;
    border: 1px solid var(--line);
    border-radius: 999px;
    background: var(--surface);
    font-size: 14px;
}
.chip.on {
    border-color: var(--api);
    background: var(--api);
    color: #fff;
}
.cat {
    scroll-margin-top: 112px;
    margin-top: 16px;
}
.cat h2 {
    margin-bottom: 8px;
    font-size: 18px;
    font-weight: 700;
}
.cat ul {
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--surface);
    overflow: hidden;
}
.cat li + li {
    border-top: 1px solid var(--line);
}
.item {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 2px 12px;
    width: 100%;
    padding: 14px 16px;
    text-align: left;
}
.item:disabled {
    cursor: default;
}
.name {
    font-weight: 600;
}
.price {
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.more {
    grid-column: 1 / -1;
    font-size: 13px;
    color: var(--muted);
}
.empty,
.tax {
    margin-top: 16px;
    font-size: 13px;
    color: var(--muted);
    text-align: center;
}
.sheet-back {
    position: fixed;
    inset: 0;
    z-index: 20;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    background: rgb(0 0 0 / 0.45);
}
.sheet {
    width: 100%;
    max-width: 640px;
    max-height: 85dvh;
    overflow-y: auto;
    padding: 20px 16px calc(16px + env(safe-area-inset-bottom));
    border-radius: 18px 18px 0 0;
    background: var(--surface);
}
.sheet-head {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    font-size: 17px;
}
.opt {
    margin-top: 16px;
}
.opt-name {
    margin-bottom: 4px;
    font-weight: 600;
}
.opt li {
    display: flex;
    justify-content: space-between;
    padding: 8px 0;
    border-bottom: 1px solid var(--line);
}
.extra {
    color: var(--muted);
}
.close {
    width: 100%;
    margin-top: 20px;
    padding: 12px;
    border-radius: 10px;
    background: var(--arang);
    color: var(--arang-fg);
    font-weight: 600;
}
</style>
