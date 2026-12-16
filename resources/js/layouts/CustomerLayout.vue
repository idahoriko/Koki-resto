<script setup lang="ts">
// Guests' screens (QR on the table): phone-first, no account and no navigation, in the look of the outlet's brand.
// "obonk" follows the printed Obonk e-menu (brick red on paper, gold, heavy capitals); "koki" is the fallback in the
// KOKI colours, showing the outlet's name and no company logo.
import { Head } from '@inertiajs/vue3';

withDefaults(defineProps<{ title?: string; subtitle?: string; theme?: string }>(), { theme: 'koki' });
</script>

<template>
    <Head>
        <link v-if="theme === 'obonk'" rel="preconnect" href="https://fonts.bunny.net" />
        <link v-if="theme === 'obonk'" href="https://fonts.bunny.net/css?family=league-spartan:400,500,600,700,800" rel="stylesheet" />
        <meta name="theme-color" :content="theme === 'obonk' ? '#9c2826' : '#1f1c1a'" />
        <link v-if="theme === 'obonk'" rel="icon" type="image/png" href="/brand/obonk/emblem-emas.png" />
    </Head>
    <div class="guest-app" :class="`theme-${theme}`">
        <header class="top">
            <template v-if="theme === 'obonk'">
                <img src="/brand/obonk/logo-putih.png" alt="Obonk Steak & Ribs" class="logo" />
                <span class="spacer" />
            </template>
            <strong v-else class="where">{{ title ?? 'Menu' }}</strong>
            <span v-if="subtitle" class="pill">{{ subtitle }}</span>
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
    /* Page (paper) and band (the brand's strong colour) */
    --page-bg: #faf9f6;
    --page-fg: #211c19;
    --page-muted: #6c625b;
    --page-accent: #e04e1b;
    --band-bg: #1f1c1a;
    --band-fg: #f6f1ec;
    --band-muted: #c4b9b1;
    --band-accent: #f2b33d;
    --top-bg: #1f1c1a;
    --line: #e0d9d3;
    --surface: #ffffff;
    --cta-bg: #e04e1b;
    --cta-fg: #ffffff;
    --heading: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
    --texture: none;
    /* Older names still used by simple guest pages */
    --bg: var(--page-bg);
    --fg: var(--page-fg);
    --muted: var(--page-muted);
    --api: var(--page-accent);
    --arang: var(--band-bg);
    --arang-fg: var(--band-fg);

    min-height: 100dvh;
    display: flex;
    flex-direction: column;
    background: var(--texture), var(--page-bg);
    color: var(--page-fg);
    font-size: 15px;
    line-height: 1.5;
}
/*
 * Text fields keep the page's ink on the paper, whatever the phone's dark mode or browser does to form fields,
 * and hints are a readable grey rather than the browser's faint default.
 */
.guest-app {
    color-scheme: light;
}
.guest-app input:not([type='checkbox']):not([type='radio']),
.guest-app textarea {
    background-color: var(--surface);
    color: var(--page-fg);
    -webkit-text-fill-color: var(--page-fg);
}
.guest-app input::placeholder,
.guest-app textarea::placeholder {
    color: var(--page-muted);
    -webkit-text-fill-color: var(--page-muted);
    opacity: 1;
}
.guest-app.theme-obonk {
    --page-bg: #f5f1ea;
    --page-fg: #2b1d1a;
    --page-muted: #7a6a64;
    --page-accent: #b83230;
    --band-bg: #b83230;
    --band-fg: #ffffff;
    --band-muted: #f6d9d4;
    --band-accent: #e4b77b;
    --top-bg: #9c2826;
    --line: #e4dbd0;
    --surface: #fffdf9;
    --cta-bg: #b83230;
    --cta-fg: #ffffff;
    --heading: 'League Spartan', 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
    /* The printed menu's paper grain */
    --texture: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='180' height='180'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='2' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 .07 0'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
}
.guest-app .top {
    position: sticky;
    top: 0;
    z-index: 10;
    display: flex;
    align-items: center;
    gap: 12px;
    height: 56px;
    padding: 0 16px;
    background: var(--texture), var(--top-bg);
    color: var(--band-fg);
}
.guest-app .logo {
    height: 38px;
    width: auto;
}
.guest-app .where,
.guest-app .spacer {
    flex: 1;
    min-width: 0;
}
.guest-app .pill {
    flex: none;
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--band-accent);
    color: #2b1d1a;
    font-family: var(--heading);
    font-size: 14px;
    font-weight: 700;
    letter-spacing: 0.02em;
}
.guest-app .body {
    flex: 1;
    width: 100%;
}
.guest-app .foot {
    position: sticky;
    bottom: 0;
    padding: 12px 16px calc(12px + env(safe-area-inset-bottom));
    background: var(--surface);
    border-top: 1px solid var(--line);
    text-align: center;
    font-size: 14px;
    color: var(--page-muted);
}
</style>
