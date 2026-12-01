// A guest's cart on the QR menu: same choices merge, prices follow today's menu, and the order ref is dropped
// whenever the cart changes so a retry never sends something the guest did not see.
import {
    addToCart,
    cartCount,
    cartTotal,
    loadCart,
    missingChoices,
    ribu,
    rupiah,
    saveCart,
    setQty,
    settleCart,
    type Cart,
    type MenuDish,
} from '@/lib/guestCart';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const sirloin: MenuDish = {
    id: 1,
    name: 'Sirloin Meltique',
    description: null,
    price: 91000,
    options: [
        {
            name: 'Ukuran',
            multiple: false,
            values: [
                { id: 10, name: 'Small', extra: 0 },
                { id: 11, name: 'Reguler', extra: 23000 },
            ],
        },
        {
            name: 'Saus',
            multiple: false,
            values: [
                { id: 20, name: 'Barbeque', extra: 0 },
                { id: 21, name: 'Mushroom', extra: 0 },
            ],
        },
    ],
};
const tea: MenuDish = { id: 2, name: 'Teh', description: null, price: 6000, options: [] };
const empty = (): Cart => ({ client_ref: null, lines: [], saved_at: Date.now() });

// The cart lives in the phone's localStorage; tests run in Node, so a small in-memory one stands in.
const store = new Map<string, string>();
vi.stubGlobal('localStorage', {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => store.set(k, String(v)),
    removeItem: (k: string) => store.delete(k),
    clear: () => store.clear(),
});
beforeEach(() => store.clear());

describe('guest cart', () => {
    it('merges the same dish with the same choices and note into one line', () => {
        let cart = addToCart(empty(), sirloin, [11, 21], 'saus dipisah', 1);
        cart = addToCart(cart, sirloin, [21, 11], ' Saus dipisah ', 2);
        cart = addToCart(cart, sirloin, [10, 21], '', 1);

        expect(cart.lines).toHaveLength(2);
        expect(cart.lines[0]).toMatchObject({ qty: 3, unit: 114000, option_names: ['Reguler', 'Mushroom'], note: 'saus dipisah' });
        expect(cartCount(cart)).toBe(4);
        expect(cartTotal(cart)).toBe(3 * 114000 + 91000);
    });

    it('names the single-choice options still missing', () => {
        expect(missingChoices(sirloin, [11])).toEqual(['Saus']);
        expect(missingChoices(sirloin, [11, 20])).toEqual([]);
    });

    it('caps portions and removes a line at zero', () => {
        let cart = addToCart(empty(), tea, [], '', 25);
        expect(cart.lines[0].qty).toBe(20);
        cart = setQty(cart, cart.lines[0].key, 0);
        expect(cart.lines).toEqual([]);
    });

    it('drops the order ref when the cart changes, so a retry never carries the change', () => {
        let cart: Cart = { ...addToCart(empty(), tea, [], '', 1), client_ref: 'ref-1' };
        cart = setQty(cart, cart.lines[0].key, 2);
        expect(cart.client_ref).toBeNull();
    });

    it("keeps the cart per table and follows today's menu", () => {
        const cart: Cart = { ...addToCart(addToCart(empty(), sirloin, [11, 20], '', 1), tea, [], '', 2), client_ref: 'ref-1' };
        saveCart('meja5', cart);

        expect(loadCart('meja5', [sirloin, tea])).toMatchObject({ client_ref: 'ref-1', lines: [{ qty: 1 }, { qty: 2 }] });
        expect(loadCart('meja6', [sirloin, tea]).lines).toEqual([]);

        // Tea is off the menu and the sirloin got dearer: the ref goes, so the server sees a new order.
        const dearer = { ...sirloin, price: 95000 };
        const reloaded = loadCart('meja5', [dearer]);
        expect(reloaded.client_ref).toBeNull();
        expect(reloaded.lines).toHaveLength(1);
        expect(reloaded.lines[0].unit).toBe(118000);
    });

    it('forgets the cart once its order is shown, and only that one', () => {
        saveCart('meja5', { ...addToCart(empty(), tea, [], '', 1), client_ref: 'ref-1' });
        settleCart('meja5', 'ref-other');
        expect(loadCart('meja5', [tea]).lines).toHaveLength(1);
        settleCart('meja5', 'ref-1');
        expect(loadCart('meja5', [tea]).lines).toEqual([]);
    });

    it('formats prices like the printed menu', () => {
        expect(ribu(203000)).toBe('203');
        expect(ribu(196900)).toBe('196,9');
        expect(rupiah(196900)).toBe('Rp196.900');
    });
});

describe('sold out', () => {
    it('drops a dish from the kept cart once it is sold out', () => {
        saveCart('meja5', addToCart(addToCart(empty(), tea, [], '', 1), sirloin, [11, 20], '', 1));

        const reloaded = loadCart('meja5', [{ ...tea, sold_out: true }, sirloin]);
        expect(reloaded.lines.map((l) => l.name)).toEqual(['Sirloin Meltique']);
        expect(reloaded.client_ref).toBeNull();
    });
});
