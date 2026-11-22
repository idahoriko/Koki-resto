import { ref } from 'vue';

/**
 * Set when a shared tablet saved an input without signal. The server could not lock the tablet (it never heard of
 * the save), so the page covers itself until the staff session is ended (StaffLayout).
 */
export const offlineLock = ref<string | null>(null);
