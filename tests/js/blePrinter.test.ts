import { describe, expect, it } from 'vitest';
import { Ticket } from '../../resources/js/lib/blePrinter';

describe('Ticket', () => {
    it('starts with the ESC/POS reset and ends with a paper feed', () => {
        const bytes = Array.from(new Ticket().line('Meja 5').feed(3).bytes());
        expect(bytes.slice(0, 2)).toEqual([0x1b, 0x40]);
        expect(bytes.slice(-3)).toEqual([0x1b, 0x64, 3]);
        expect(String.fromCharCode(...bytes.slice(2, 9))).toBe('Meja 5\n');
    });

    it('prints accented letters plainly and other characters as a question mark', () => {
        const bytes = Array.from(new Ticket().text('Café ✓').bytes()).slice(2);
        expect(String.fromCharCode(...bytes)).toBe('Cafe ?');
    });

    it('switches large and bold text with ESC ! and ESC E', () => {
        const bytes = Array.from(new Ticket().big(true).bold(true).big(false).bytes()).slice(2);
        expect(bytes).toEqual([0x1b, 0x21, 0x30, 0x1b, 0x45, 1, 0x1b, 0x21, 0]);
    });
});
