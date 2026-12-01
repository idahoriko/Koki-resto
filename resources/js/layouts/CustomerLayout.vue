<script setup lang="ts">
// Guests' screens (QR on the table): a phone-first page in KOKI colours, no account and no navigation.
defineProps<{ title?: string; subtitle?: string }>();
</script>

<template>
    <div class="guest-app">
        <header class="top">
            <img src="/brand/koki/koki-ikon-terang.svg" alt="" class="mark" />
            <div class="where">
                <strong>{{ title ?? 'Menu' }}</strong>
                <small v-if="subtitle">{{ subtitle }}</small>
            </div>
        </header>
        <main class="body">
            <slot />
        </main>
        <div v-if="$slots.foot" class="foot">
            <slot name="foot" />
        </div>
    </div>
</template>

<style>
.guest-app {
    --api: #e04e1b;
    --api-soft: #fbe5dc;
    --arang: #1f1c1a;
    --arang-fg: #f3ede8;
    --bg: #faf9f6;
    --surface: #ffffff;
    --line: #e0d9d3;
    --fg: #211c19;
    --muted: #6c625b;
    min-height: 100dvh;
    display: flex;
    flex-direction: column;
    background: var(--bg);
    color: var(--fg);
    font-size: 15px;
    line-height: 1.5;
}
@media (prefers-color-scheme: dark) {
    .guest-app {
        --api-soft: #3a1d14;
        --arang: #0e0c0b;
        --bg: #151210;
        --surface: #1f1b18;
        --line: #3a332e;
        --fg: #efe8e2;
        --muted: #a99e95;
    }
}
.guest-app .top {
    position: sticky;
    top: 0;
    z-index: 10;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    background: var(--arang);
    color: var(--arang-fg);
}
.guest-app .mark {
    width: 32px;
    height: 32px;
}
.guest-app .where {
    display: flex;
    flex-direction: column;
    line-height: 1.25;
}
.guest-app .where small {
    opacity: 0.75;
}
.guest-app .body {
    flex: 1;
    width: 100%;
    max-width: 640px;
    margin: 0 auto;
    padding: 0 16px 24px;
}
.guest-app .foot {
    position: sticky;
    bottom: 0;
    padding: 12px 16px calc(12px + env(safe-area-inset-bottom));
    background: var(--surface);
    border-top: 1px solid var(--line);
    text-align: center;
    font-size: 14px;
    color: var(--muted);
}
</style>
