<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

interface Props {
    className?: HTMLAttributes['class'];
}

defineProps<Props>();
</script>

<template>
    <!-- KOKI icon: the "O" ring with the flame drop (KOKI-logo-files/koki-ikon-utama.svg). -->
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 -2 104 104" :class="className" v-bind="$attrs" aria-hidden="true">
        <circle cx="52" cy="50" r="40" fill="none" stroke="currentColor" stroke-width="24" />
        <path
            d="M52 30C60 42 65 50 65 58C65 66 59 72 52 72C45 72 39 66 39 58C39 50 44 42 52 30Z"
            fill="#E04E1B"
        />
    </svg>
</template>
