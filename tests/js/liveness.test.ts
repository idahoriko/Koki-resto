import { describe, expect, it } from 'vitest';
import { clockTime, isStale, STALE_AFTER_MS } from '../../resources/js/lib/liveness';

describe('isStale', () => {
    const t0 = 1_000_000;

    it('stays fresh while refreshes keep coming', () => {
        expect(isStale(t0, t0 + 4_000, true)).toBe(false);
        expect(isStale(t0, t0 + STALE_AFTER_MS, true)).toBe(false);
    });

    it('turns stale after the limit without a refresh', () => {
        expect(isStale(t0, t0 + STALE_AFTER_MS + 1, true)).toBe(true);
        expect(isStale(t0, t0 + 6_000, true, 5_000)).toBe(true);
    });

    it('turns stale at once when the device is offline', () => {
        expect(isStale(t0, t0, false)).toBe(true);
    });
});

describe('clockTime', () => {
    it('writes hours and minutes the Indonesian way', () => {
        expect(clockTime(new Date(2026, 11, 2, 14, 5).getTime())).toBe('14.05');
    });
});
