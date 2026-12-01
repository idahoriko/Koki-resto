/** A screen counts as out of date this long after its last successful refresh: three or four missed polls. */
export const STALE_AFTER_MS = 15_000;

/** True when the device reports no network, or nothing came through for longer than the limit. */
export function isStale(lastOkAt: number, now: number, online: boolean, limitMs = STALE_AFTER_MS): boolean {
    return !online || now - lastOkAt > limitMs;
}

/** "14.05": the clock time staff read on the banner, in the device's own time zone. */
export function clockTime(ms: number): string {
    return new Date(ms).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
}
