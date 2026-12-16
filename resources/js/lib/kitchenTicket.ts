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
    lines: { name: string; qty: number; options: string[]; note: string | null }[];
};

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

/** ESC/POS bytes of a ticket on 58 mm paper: station and table large, dishes tall and bold, options and notes under. */
export function ticketBytes(t: KitchenTicket): Uint8Array {
    const W = Ticket.WIDTH;
    const p = new Ticket().center(true);
    if (t.kind === 'cancel') p.big(true).line('** BATAL **').big(false);
    if (t.kind === 'reprint') p.bold(true).line('CETAK ULANG').bold(false);
    p.big(true);
    wrap(t.label.toUpperCase(), W / 2).forEach((l) => p.line(l));
    wrap(t.place.toUpperCase(), W / 2).forEach((l) => p.line(l));
    p.big(false);
    if (t.guest) wrap(t.guest, W).forEach((l) => p.line(l));
    p.line([`#${t.number}`, t.time, t.waiter].filter(Boolean).join(' - '));
    p.center(false).rule();
    for (const d of t.lines) {
        p.tall(true).bold(true);
        wrap(`${t.kind === 'cancel' ? '-' : ''}${d.qty}x ${d.name}`, W, '   ').forEach((l) => p.line(l));
        p.bold(false).tall(false);
        if (d.options.length) wrap(d.options.join(', '), W, '   ').forEach((l) => p.line(`   ${l.trimStart()}`));
        if (d.note) wrap(`! ${d.note}`, W, '     ').forEach((l, i) => p.line(i ? l : `   ${l}`));
    }
    if (t.reason) {
        p.rule();
        wrap(`Alasan: ${t.reason}`, W).forEach((l) => p.line(l));
    }

    return p.rule().feed(4).bytes();
}
