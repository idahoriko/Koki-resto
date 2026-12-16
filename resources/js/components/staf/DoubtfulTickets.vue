<script setup lang="ts">
import { dismissDoubt, printAgain, station } from '@/lib/printerStation';
import { computed, ref } from 'vue';

// Tickets sent to a printer just before it dropped (lib/printerStation.ts): on every staff page of the printing
// device, until the staff say whether they came out.
const list = computed(() => station.doubtful);
const printers = computed(() => [...new Set(list.value.map((d) => d.printer))].join(', '));
const busy = ref(false);

async function again(ids: number[]) {
    busy.value = true;
    await printAgain(ids);
    busy.value = false;
}
</script>

<template>
    <section v-if="list.length" class="doubt" role="alert">
        <p>
            <b>Printer {{ printers }} putus tepat setelah mencetak.</b> Tiket ini mungkin tidak keluar. Cek di dapur/bar, lalu pilih:
        </p>
        <ul>
            <li v-for="d in list" :key="d.id">
                <div>
                    <b>{{ d.label }} · {{ d.place }}</b> <small>{{ d.time }}</small>
                    <small class="dishes">{{ d.dishes }}</small>
                </div>
                <div class="acts">
                    <button type="button" class="chip" :disabled="busy" @click="again([d.id])">Cetak lagi</button>
                    <button type="button" class="chip" :disabled="busy" @click="dismissDoubt([d.id])">Sudah keluar</button>
                </div>
            </li>
        </ul>
        <div v-if="list.length > 1" class="acts">
            <button type="button" class="btn" :disabled="busy" @click="again(list.map((d) => d.id))">Cetak lagi semua</button>
            <button type="button" class="chip" :disabled="busy" @click="dismissDoubt()">Semua sudah keluar</button>
        </div>
        <small>Tiket cetak lagi bertuliskan "CETAK LAGI" dan keluar setelah printer tersambung.</small>
    </section>
</template>

<style scoped>
.doubt {
    display: grid;
    gap: 10px;
    width: min(100% - 32px, 608px);
    margin: 16px auto 0;
    padding: 12px 14px;
    border-radius: 14px;
    background: var(--bad-soft);
    color: var(--bad);
}
ul {
    display: grid;
    gap: 8px;
}
li {
    display: grid;
    gap: 6px;
    padding: 8px 10px;
    border-radius: 10px;
    background: var(--surface);
    color: var(--ink, inherit);
}
.dishes {
    display: block;
}
.acts {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
</style>
