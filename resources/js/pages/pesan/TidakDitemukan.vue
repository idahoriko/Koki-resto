<script setup lang="ts">
import CustomerLayout from '@/layouts/CustomerLayout.vue';
import { Head } from '@inertiajs/vue3';

defineProps<{ message?: string }>();
</script>

<template>
    <Head title="Meja tidak dikenali" />
    <CustomerLayout title="Meja tidak dikenali">
        <div class="msg">
            <p class="big">{{ message ?? 'QR ini tidak bisa dipakai.' }}</p>
            <p v-if="message">Silakan minta bantuan pelayan.</p>
            <p v-else>Stikernya mungkin sudah diganti atau mejanya tidak dipakai lagi. Silakan minta bantuan pelayan.</p>
        </div>
    </CustomerLayout>
</template>

<style scoped>
.msg {
    max-width: 640px;
    margin: 48px auto 0;
    padding: 0 16px;
    text-align: center;
    color: var(--muted);
}
.big {
    margin-bottom: 8px;
    font-size: 20px;
    font-weight: 700;
    color: var(--fg);
}
</style>
