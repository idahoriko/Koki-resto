import { CHANGED_EVENT, flush, list, remove, type OutboxItem } from '@/lib/outbox';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const RETRY_MS = 30_000;

/**
 * The device queue for a staff page. With `send: true` (StaffLayout, once per page) it also sends waiting inputs:
 * when the page opens, when the phone gets signal back, and every 30 seconds while something waits.
 */
export function useOutbox(options: { send?: boolean } = {}) {
    const items = ref<OutboxItem[]>([]);
    const sending = ref(false);
    let timer: ReturnType<typeof setInterval> | undefined;

    const refresh = async () => {
        items.value = await list();
    };

    const sendNow = async () => {
        if (sending.value || !items.value.some((i) => i.state === 'waiting')) return;
        sending.value = true;
        try {
            await flush();
        } finally {
            sending.value = false;
            await refresh();
        }
    };

    onMounted(async () => {
        window.addEventListener(CHANGED_EVENT, refresh);
        await refresh();
        if (!options.send) return;
        window.addEventListener('online', sendNow);
        timer = setInterval(sendNow, RETRY_MS);
        await sendNow();
    });

    onBeforeUnmount(() => {
        window.removeEventListener(CHANGED_EVENT, refresh);
        window.removeEventListener('online', sendNow);
        clearInterval(timer);
    });

    return {
        items,
        sending,
        waiting: computed(() => items.value.filter((i) => i.state === 'waiting').length),
        failed: computed(() => items.value.filter((i) => i.state === 'failed').length),
        sendNow,
        remove,
    };
}
