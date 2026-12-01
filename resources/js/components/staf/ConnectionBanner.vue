<script setup lang="ts">
// Shown over a station, kitchen or bar screen that stopped refreshing (useLiveScreen), so nobody trusts a stale list.
defineProps<{ since: string; what: string }>();
</script>

<template>
    <div class="offline" role="alert">
        <strong>Tidak tersambung sejak {{ since }}</strong>
        <span>{{ what }} baru tidak muncul. Cek Wi-Fi atau sinyal; layar diperbarui sendiri saat tersambung lagi.</span>
    </div>
</template>

<style scoped>
.offline {
    position: sticky;
    top: 0;
    z-index: 30;
    display: grid;
    gap: 2px;
    margin-bottom: 12px;
    padding: 14px 16px;
    border-radius: 14px;
    background: #b91c1c;
    color: #fff;
    text-align: center;
    box-shadow: 0 6px 18px rgb(0 0 0 / 0.25);
    animation: pulse 1.6s ease-in-out infinite;
}
.offline strong {
    font-size: 18px;
}
.offline span {
    font-size: 14px;
}
@keyframes pulse {
    50% {
        background: #7f1d1d;
    }
}
@media (prefers-reduced-motion: reduce) {
    .offline {
        animation: none;
    }
}
</style>
