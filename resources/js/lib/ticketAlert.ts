// When the tablet of a printer device sounds (lib/printerStation): once for every new ticket, printed or not, and an
// alarm while tickets wait for a printer that is not connected. Kept apart from the sound itself so it can be tested.

/** Each station rings at its own pitch, as on the kitchen and bar screens, so tablets side by side can be told apart. */
export const STATION_PITCH: Record<string, number> = { dapur: 660, bar: 1320, barista: 990, pastry: 520 };

/** Tickets of the device's stations whose printer is not connected (PrinterController::queue, KitchenTickets::waiting). */
export type WaitingTickets = { station: string; label: string; ids: number[]; seconds: number };

/** A printer back within this many seconds (connected again by the page) raises no alarm: KitchenTickets::DROP_SECONDS. */
export const ALARM_AFTER_SECONDS = 20;
/** The alarm repeats this often while tickets wait, like the stale alarm of the live screens. */
export const ALARM_EVERY_MS = 30000;
const REMEMBER = 300;

export class TicketAlerts {
    private heard = new Set<number>();
    private alarmedAt = -Infinity;

    /**
     * What one answer of the queue sounds like. `ring`: the pitch of the first ticket not heard before, whether it
     * prints now or waits for its printer (each ticket rings once, also when its print failed and it comes again).
     * `alarm`: tickets wait longer than ALARM_AFTER_SECONDS for a printer, at most every ALARM_EVERY_MS, and not in
     * the same answer as a ring.
     */
    check(tickets: { id: number; station: string }[], waiting: WaitingTickets[], now: number): { ring: number | null; alarm: boolean } {
        const all = [...tickets, ...waiting.flatMap((w) => w.ids.map((id) => ({ id, station: w.station })))];
        const fresh = all.filter((t) => !this.heard.has(t.id));
        fresh.forEach((t) => this.heard.add(t.id));
        while (this.heard.size > REMEMBER) this.heard.delete(this.heard.values().next().value as number);

        if (fresh.length) return { ring: STATION_PITCH[fresh[0].station] ?? 880, alarm: false };

        const late = waiting.some((w) => w.ids.length && w.seconds >= ALARM_AFTER_SECONDS);
        if (!late) {
            this.alarmedAt = -Infinity;

            return { ring: null, alarm: false };
        }
        if (now - this.alarmedAt < ALARM_EVERY_MS) return { ring: null, alarm: false };
        this.alarmedAt = now;

        return { ring: null, alarm: true };
    }
}
