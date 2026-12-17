import { describe, expect, it } from 'vitest';
import { buzzerBytes, buzzerTest, ticketBytes, wrap, type KitchenTicket } from '../../resources/js/lib/kitchenTicket';

// The printed text without the ESC/POS commands (ESC @ is two bytes; ESC !, E, a and d carry one more).
const text = (bytes: Uint8Array) => {
    let out = '';
    for (let i = 0; i < bytes.length; i++) {
        if (bytes[i] === 0x1b) i += bytes[i + 1] === 0x40 ? 1 : 2;
        else if (bytes[i] === 0x1d) i += 3;
        else out += String.fromCharCode(bytes[i]);
    }

    return out;
};

const ticket = (over: Partial<KitchenTicket> = {}): KitchenTicket => ({
    id: 1,
    station: 'dapur',
    label: 'Dapur',
    kind: 'order',
    place: 'Meja 5',
    channel: null,
    guest: 'Budi',
    number: 42,
    time: '19.05',
    waiter: 'Rina',
    reason: null,
    lines: [{ name: 'Sirloin Wagyu', qty: 2, options: ['Medium Well', 'Saus BBQ'], note: 'saus dipisah' }],
    ...over,
});

describe('wrap', () => {
    it('keeps words whole and indents the following lines', () => {
        expect(wrap('2x Chicken Steak Crispy Black Pepper Spesial', 16, '   ')).toEqual([
            '2x Chicken Steak',
            '   Crispy Black',
            '   Pepper',
            '   Spesial',
        ]);
    });

    it('cuts a word longer than the line', () => {
        expect(wrap('ABCDEFGHIJ', 4)).toEqual(['ABCD', 'EFGH', 'IJ']);
    });
});

describe('ticketBytes', () => {
    it('prints the station, the table, the dishes with their options and the note', () => {
        const out = text(ticketBytes(ticket()));
        expect(out).toContain('DAPUR\nMEJA 5\n');
        expect(out).toContain('#42 - 19.05 - Rina');
        expect(out).toContain('2x Sirloin Wagyu\n   Medium Well, Saus BBQ\n   ! saus dipisah\n');
    });

    it('marks a cancel ticket and its reason, with the cancelled portions', () => {
        const out = text(
            ticketBytes(ticket({ kind: 'cancel', reason: 'Bahan habis', lines: [{ name: 'Sirloin Wagyu', qty: 1, options: [], note: null }] })),
        );
        expect(out).toContain('** BATAL **');
        expect(out).toContain('-1x Sirloin Wagyu');
        expect(out).toContain('Alasan: Bahan habis');
    });

    it('fills 80 mm paper: 48 characters a line, dishes large, and a cut at the end', () => {
        const bytes = ticketBytes(ticket({ lines: [{ name: 'Chicken Steak Crispy Black Pepper', qty: 1, options: [], note: null }] }), 80);
        const out = text(bytes);
        expect(out).toContain('-'.repeat(48));
        expect(out).toContain('1x Chicken Steak Crispy\n   Black Pepper\n');
        expect(Array.from(bytes.slice(-4))).toEqual([0x1d, 0x56, 0x42, 0x00]);
    });

    it('says when a ticket is printed again', () => {
        expect(text(ticketBytes(ticket({ kind: 'reprint', approved: 'Budi' })))).toContain('CETAK ULANG\ndisetujui Budi\n');
        expect(text(ticketBytes(ticket({ again_of: 7 })))).toContain('CETAK LAGI\nprinter sempat putus - cek dobel\n');
        expect(text(ticketBytes(ticket()))).not.toContain('CETAK LAGI');
    });
});

describe('printer buzzer', () => {
    it('adds nothing unless a buzzer is chosen', () => {
        expect(ticketBytes(ticket(), 58, 'off')).toEqual(ticketBytes(ticket(), 58));
        expect(buzzerBytes('off')).toEqual([]);
    });

    it('sounds the buzzer (ESC B 3 3) after the ticket, behind the feed on 58 mm and the cut on 80 mm', () => {
        const plain = Array.from(ticketBytes(ticket(), 58));
        const beep = Array.from(ticketBytes(ticket(), 58, 'beep'));
        expect(beep).toEqual([...plain, 0x1b, 0x42, 3, 3]);
        expect(beep.slice(-7, -4)).toEqual([0x1b, 0x64, 4]);

        const wide = Array.from(ticketBytes(ticket(), 80, 'beep'));
        expect(wide.slice(-8)).toEqual([0x1d, 0x56, 0x42, 0x00, 0x1b, 0x42, 3, 3]);
    });

    it('leaves nothing a printer without a buzzer could print', () => {
        const beep = buzzerBytes('beep');
        // ESC, the command letter, then two parameters that are control bytes printing nothing (no HT, LF, FF, CR or
        // BEL, which Star printers read as the drawer), and no line feed after them to print a stray letter: the
        // next ticket's ESC @ clears it.
        expect(beep.slice(0, 2)).toEqual([0x1b, 0x42]);
        beep.slice(2).forEach((n) => {
            expect(n).toBeGreaterThanOrEqual(1);
            expect(n).toBeLessThanOrEqual(6);
        });
        // Nothing after the buzzer prints the buffer (line feed, ESC d feed, GS V cut).
        const bytes = Array.from(ticketBytes(ticket(), 58, 'beep'));
        expect(bytes.slice(bytes.lastIndexOf(0x0a) + 1)).toEqual([0x1b, 0x64, 4, 0x1b, 0x42, 3, 3]);
    });

    it('pulses the cash-drawer port for a bell plugged into it (ESC p 0, 200 ms on)', () => {
        expect(buzzerBytes('drawer')).toEqual([0x1b, 0x70, 0, 100, 250]);
        expect(Array.from(ticketBytes(ticket(), 80, 'drawer')).slice(-5)).toEqual([0x1b, 0x70, 0, 100, 250]);
    });

    it('tries the buzzer alone, after a reset, without printing a line', () => {
        expect(Array.from(buzzerTest('beep'))).toEqual([0x1b, 0x40, 0x1b, 0x42, 3, 3]);
        expect(Array.from(buzzerTest('drawer'))).toEqual([0x1b, 0x40, 0x1b, 0x70, 0, 100, 250]);
    });
});
