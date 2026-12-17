import { describe, expect, it } from 'vitest';
import { ALARM_AFTER_SECONDS, ALARM_EVERY_MS, STATION_PITCH, TicketAlerts, type WaitingTickets } from '../../resources/js/lib/ticketAlert';

const kitchen = (id: number) => ({ id, station: 'dapur' });
const bar = (id: number) => ({ id, station: 'bar' });
const waits = (ids: number[], seconds: number, station = 'bar'): WaitingTickets => ({ station, label: 'Bar', ids, seconds });

describe('TicketAlerts', () => {
    it('rings once for every new ticket, at the pitch of its station', () => {
        const a = new TicketAlerts();
        expect(a.check([kitchen(1)], [], 0)).toEqual({ ring: STATION_PITCH.dapur, alarm: false });
        // The same ticket again (its print failed, or it was not reported yet): silent.
        expect(a.check([kitchen(1)], [], 3000)).toEqual({ ring: null, alarm: false });
        expect(a.check([kitchen(1), bar(2)], [], 6000)).toEqual({ ring: STATION_PITCH.bar, alarm: false });
        expect(a.check([], [], 9000)).toEqual({ ring: null, alarm: false });
    });

    it('rings for a ticket that waits for its printer, and not again when it prints later', () => {
        const a = new TicketAlerts();
        expect(a.check([], [waits([5], 0)], 0).ring).toBe(STATION_PITCH.bar);
        expect(a.check([bar(5)], [], 3000).ring).toBeNull();
    });

    it('sounds the alarm while tickets wait too long for a printer, every half minute, until they print', () => {
        const a = new TicketAlerts();
        a.check([], [waits([5], 0)], 0);
        expect(a.check([], [waits([5], ALARM_AFTER_SECONDS - 1)], 3000).alarm).toBe(false);
        expect(a.check([], [waits([5], ALARM_AFTER_SECONDS)], 6000).alarm).toBe(true);
        expect(a.check([], [waits([5], ALARM_AFTER_SECONDS + 3)], 9000).alarm).toBe(false);
        expect(a.check([], [waits([5], 50)], 6000 + ALARM_EVERY_MS).alarm).toBe(true);

        // Printed: quiet; tickets waiting long again sound at once.
        expect(a.check([bar(5)], [], 40000)).toEqual({ ring: null, alarm: false });
        a.check([], [waits([6], 0)], 41000);
        expect(a.check([], [waits([6], 25)], 44000).alarm).toBe(true);
    });

    it('rings for a new ticket before it sounds the alarm', () => {
        const a = new TicketAlerts();
        a.check([], [waits([5], 0)], 0);
        expect(a.check([], [waits([5, 6], 30)], 3000)).toEqual({ ring: STATION_PITCH.bar, alarm: false });
        expect(a.check([], [waits([5, 6], 33)], 6000)).toEqual({ ring: null, alarm: true });
    });
});
