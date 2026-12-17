import { Ticket } from '@/lib/blePrinter';

// A kitchen or bar ticket as the server keeps it (App\Http\Controllers\Staff\PrinterController::queue).
export type KitchenTicket = {
    id: number;
    station: string;
    label: string;
    kind: 'order' | 'cancel' | 'reprint';
    place: string;
    channel: string | null;
    guest: string | null;
    number: number;
    time: string;
    waiter: string | null;
    reason: string | null;
    /** The manager who approved a reprint. */
    approved?: string | null;
    /** Printed again after a printer drop: the id of the ticket that may not have come out. */
    again_of?: number | null;
    lines: { name: string; qty: number; options: string[]; note: string | null }[];
};

/** Paper widths of the outlets' receipt printers, in mm. */
export type Paper = 58 | 80;
export const PAPERS: Paper[] = [58, 80];

/** Characters a line in the normal font. */
export const columns = (paper: Paper) => (paper === 80 ? 48 : 32);

/**
 * How the printer calls the staff when a ticket comes out, chosen per printer on the device: not at all (most small
 * 58 mm printers have no buzzer), its own buzzer, or a bell plugged into its cash-drawer port.
 */
export type Buzzer = 'off' | 'beep' | 'drawer';
export const BUZZERS: Buzzer[] = ['off', 'beep', 'drawer'];

/**
 * The buzzer command, sent after the ticket.
 * - beep: ESC B n t, the buzzer of Xprinter-type printers and the many brands built on them: n beeps, t their length
 *   (1-9; the unit differs by maker). Epson printers use another command. Both values are control bytes that print
 *   nothing, and no line feed follows: a printer that does not know ESC B keeps at most the letter in its line
 *   buffer, which the next ticket's ESC @ clears unprinted.
 * - drawer: ESC p 0 t1 t2, the cash-drawer pulse every ESC/POS printer knows (200 ms on), for a bell on the RJ11 port.
 */
export function buzzerBytes(buzzer: Buzzer): number[] {
    if (buzzer === 'beep') return [0x1b, 0x42, 3, 3];
    if (buzzer === 'drawer') return [0x1b, 0x70, 0, 100, 250];

    return [];
}

/** Only the buzzer, to try it: printers clear what they keep at the next ESC @, so nothing is printed. */
export const buzzerTest = (buzzer: Buzzer): Uint8Array => new Uint8Array([0x1b, 0x40, ...buzzerBytes(buzzer)]);

/** Words onto lines of at most `width` characters; the lines after the first start with `indent`. */
export function wrap(text: string, width: number, indent = ''): string[] {
    const out: string[] = [];
    let line = '';
    for (const word of text.split(/\s+/).filter(Boolean)) {
        const lead = out.length ? indent : '';
        if (line && lead.length + line.length + 1 + word.length > width) {
            out.push(lead + line);
            line = '';
        }
        let w = word;
        while ((out.length ? indent : '').length + w.length > width) {
            const room = width - (out.length ? indent : '').length;
            out.push((out.length ? indent : '') + w.slice(0, room));
            w = w.slice(room);
        }
        line = line ? `${line} ${w}` : w;
    }
    if (line || !out.length) out.push((out.length ? indent : '') + line);

    return out;
}

/**
 * ESC/POS bytes of a ticket. Station and table are printed large. On 58 mm paper the dishes are tall and bold
 * (32 a line). On 80 mm paper the dishes are large (24 a line), with the options, notes and order line tall
 * (48 a line), and the paper is cut where the printer has a cutter. The buzzer, when chosen, sounds after the ticket.
 */
export function ticketBytes(t: KitchenTicket, paper: Paper = 58, buzzer: Buzzer = 'off'): Uint8Array {
    const W = columns(paper);
    const wide = paper === 80;
    const p = new Ticket(W).center(true);
    // The font size command resets bold, so bold is set after it.
    const size = (big: boolean, tall: boolean) => (big ? p.big(true) : tall ? p.tall(true) : p.tall(false));
    if (t.again_of) size(false, wide).bold(true).line('CETAK LAGI').bold(false).line('printer sempat putus - cek dobel');
    if (t.kind === 'cancel') p.big(true).line('** BATAL **').big(false);
    if (t.kind === 'reprint') {
        size(false, wide).bold(true).line('CETAK ULANG').bold(false);
        if (t.approved) p.line(`disetujui ${t.approved}`);
    }
    size(true, false);
    wrap(t.label.toUpperCase(), W / 2).forEach((l) => p.line(l));
    wrap(t.place.toUpperCase(), W / 2).forEach((l) => p.line(l));
    size(false, wide);
    if (t.guest) wrap(t.guest, W).forEach((l) => p.line(l));
    p.line([`#${t.number}`, t.time, t.waiter].filter(Boolean).join(' - '));
    size(false, false).center(false).rule();
    for (const d of t.lines) {
        const room = wide ? W / 2 : W;
        size(wide, !wide).bold(true);
        wrap(`${t.kind === 'cancel' ? '-' : ''}${d.qty}x ${d.name}`, room, '   ').forEach((l) => p.line(l));
        p.bold(false);
        size(false, wide);
        if (d.options.length) wrap(d.options.join(', '), W, '   ').forEach((l) => p.line(`   ${l.trimStart()}`));
        if (d.note) wrap(`! ${d.note}`, W, '     ').forEach((l, i) => p.line(i ? l : `   ${l}`));
        size(false, false);
        if (wide) p.line();
    }
    if (t.reason) {
        p.rule();
        size(false, wide);
        wrap(`Alasan: ${t.reason}`, W).forEach((l) => p.line(l));
        size(false, false);
    }
    p.rule().feed(4);
    if (wide) p.cut();

    return p.raw(buzzerBytes(buzzer)).bytes();
}
