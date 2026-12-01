import { clockTime, isStale } from '@/lib/liveness';
import { router, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

/** While a screen is out of date, onStale runs again this often (staff look up at a repeated sound). */
const REMIND_MS = 30_000;

/**
 * Keeps a screen people watch (service station, kitchen and bar, a guest's order status) up to date by polling the
 * given props, and says when it no longer is: as soon as the device reports no network, or after a while with no
 * successful refresh (Wi-Fi gone, server unreachable). Failed refreshes never put an error page over the screen.
 * Polling goes on while the tab is in the background, and the screen refreshes at once when the network is back.
 */
export function useLiveScreen(intervalMs: number, only: string[], options: { onStale?: () => void } = {}) {
    const lastOkAt = ref(Date.now());
    const now = ref(Date.now());
    const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine);
    const stopped = ref(false);

    const poll = usePoll(intervalMs, { only }, { keepAlive: true });
    // Any successful visit counts, including the reload after a tap on the screen.
    const offSuccess = router.on('success', () => (lastOkAt.value = Date.now()));
    const offInvalid = router.on('invalid', (e) => e.preventDefault());
    const offException = router.on('exception', (e) => e.preventDefault());

    const refresh = () => router.reload({ only });
    const goOnline = () => {
        online.value = true;
        if (!stopped.value) refresh();
    };
    const goOffline = () => (online.value = false);
    window.addEventListener('online', goOnline);
    window.addEventListener('offline', goOffline);

    const stale = computed(() => !stopped.value && isStale(lastOkAt.value, now.value, online.value));
    const since = computed(() => clockTime(lastOkAt.value));

    let remindedAt = 0;
    const clock = setInterval(() => {
        now.value = Date.now();
        if (stale.value && now.value - remindedAt >= REMIND_MS) {
            remindedAt = now.value;
            options.onStale?.();
        }
    }, 1000);
    watch(stale, (s) => {
        if (!s) remindedAt = 0;
    });

    /** Stops polling for good (an order that is final); the screen then no longer counts as out of date. */
    const stop = () => {
        stopped.value = true;
        poll.stop();
    };

    onBeforeUnmount(() => {
        poll.stop();
        offSuccess();
        offInvalid();
        offException();
        window.removeEventListener('online', goOnline);
        window.removeEventListener('offline', goOffline);
        clearInterval(clock);
    });

    return { stale, since, stop };
}
