<script setup lang="ts">
import StaffLayout from '@/layouts/StaffLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({ code: '' });
const submit = () => form.post(route('staf.pair.store'));
</script>

<template>
    <StaffLayout title="Pasang perangkat">
        <Head title="Pasang perangkat" />
        <form class="card pair" @submit.prevent="submit">
            <p>HP atau tablet ini belum terdaftar untuk outlet mana pun.</p>
            <p class="hint">
                Minta back office membuat kode di menu <b>Perangkat</b>, lalu ketik kodenya di sini. Kode berlaku 15 menit dan hanya bisa dipakai
                sekali.
            </p>
            <div class="field">
                <label class="flabel" for="code">Kode pemasangan</label>
                <input
                    id="code"
                    v-model="form.code"
                    class="input code"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    maxlength="16"
                    placeholder="ABCD-2345"
                    autofocus
                />
                <span v-if="form.errors.code" class="err">{{ form.errors.code }}</span>
            </div>
            <button class="btn" :disabled="form.processing || form.code.length < 8">Pasang</button>
        </form>
    </StaffLayout>
</template>

<style scoped>
.pair {
    display: grid;
    gap: 14px;
}
.code {
    font-family: ui-monospace, Menlo, monospace;
    font-size: 24px;
    letter-spacing: 0.15em;
    text-align: center;
    text-transform: uppercase;
}
</style>
