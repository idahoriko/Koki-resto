// A guest's cart on the QR menu, kept on the phone per table so a reload or a locked screen keeps it.
// Prices here are only for showing; the server prices the order again from the menu when it arrives.

import { clearDraft, loadDraft, saveDraft } from '@/lib/draft';

export type MenuOption = { name: string; multiple: boolean; values: { id: number; name: string; extra: number }[] };
export type MenuDish = { id: number; name: string; description: string | null; price: number; sold_out?: boolean; options: MenuOption[] };

export type CartLine = {
    key: string;
    item_id: number;
    name: string;
    option_ids: number[];
    option_names: string[];
    unit: number;
    qty: number;
    note: string;
};

// editing: the sent order this cart changes (while it still waits for the service station), with the version shown.
export type Cart = { client_ref: string | null; lines: CartLine[]; saved_at: number; editing?: { ref: string; revision: number } | null };

export const MAX_QTY = 20;
const KEEP_MS = 6 * 60 * 60 * 1000;

const storageKey = (code: string) => `koki-pesan:${code}`;
const emptyCart = (): Cart => ({ client_ref: null, lines: [], saved_at: Date.now() });

/** The same dish with the same choices and note is one line with a bigger quantity. */
export function lineKey(itemId: number, optionIds: number[], note: string): string {
    return [itemId, [...optionIds].sort((a, b) => a - b).join('.'), note.trim().toLowerCase()].join('|');
}

/** Unit price as shown: dish price plus the extras of the chosen values. */
export function unitPrice(dish: MenuDish, optionIds: number[]): number {
    const extras = dish.options.flatMap((o) => o.values).filter((v) => optionIds.includes(v.id));
    return dish.price + extras.reduce((sum, v) => sum + v.extra, 0);
}

/** Single-choice options still without a value, by name. */
export function missingChoices(dish: MenuDish, optionIds: number[]): string[] {
    return dish.options.filter((o) => !o.multiple && !o.values.some((v) => optionIds.includes(v.id))).map((o) => o.name);
}

export function addToCart(cart: Cart, dish: MenuDish, optionIds: number[], note: string, qty: number): Cart {
    const key = lineKey(dish.id, optionIds, note);
    const names = dish.options
        .flatMap((o) => o.values)
        .filter((v) => optionIds.includes(v.id))
        .map((v) => v.name);
    const existing = cart.lines.find((l) => l.key === key);
    const lines = existing
        ? cart.lines.map((l) => (l.key === key ? { ...l, qty: Math.min(MAX_QTY, l.qty + qty) } : l))
        : [
              ...cart.lines,
              {
                  key,
                  item_id: dish.id,
                  name: dish.name,
                  option_ids: [...optionIds],
                  option_names: names,
                  unit: unitPrice(dish, optionIds),
                  qty: Math.min(MAX_QTY, qty),
                  note: note.trim(),
              },
          ];
    // A changed cart is a new order: a retry of the old one must not carry the change.
    return { client_ref: null, lines, saved_at: Date.now(), editing: cart.editing ?? null };
}

export function setQty(cart: Cart, key: string, qty: number): Cart {
    const lines =
        qty <= 0 ? cart.lines.filter((l) => l.key !== key) : cart.lines.map((l) => (l.key === key ? { ...l, qty: Math.min(MAX_QTY, qty) } : l));
    return { client_ref: null, lines, saved_at: Date.now(), editing: cart.editing ?? null };
}

export type SentLine = { item_id: number; option_ids: number[]; name: string; options: string[]; note: string | null; qty: number; subtotal: number };

/** A sent order put back in the cart to change it; the server prices it again when the change is saved. */
export function cartFromOrder(ref: string, revision: number, lines: SentLine[]): Cart {
    return {
        client_ref: null,
        saved_at: Date.now(),
        editing: { ref, revision },
        lines: lines
            .filter((l) => l.qty > 0)
            .map((l) => ({
                key: lineKey(l.item_id, l.option_ids, l.note ?? ''),
                item_id: l.item_id,
                name: l.name,
                option_ids: [...l.option_ids],
                option_names: [...l.options],
                unit: l.subtotal / l.qty,
                qty: Math.min(MAX_QTY, l.qty),
                note: l.note ?? '',
            })),
    };
}

/** Leaves the change of a sent order: the cart starts empty again. */
export function stopEditing(code: string): Cart {
    clearDraft(storageKey(code));
    return emptyCart();
}

export function cartCount(cart: Cart): number {
    return cart.lines.reduce((sum, l) => sum + l.qty, 0);
}

export function cartTotal(cart: Cart): number {
    return cart.lines.reduce((sum, l) => sum + l.unit * l.qty, 0);
}

/**
 * The cart kept for this table, checked against today's menu: dishes no longer offered, or whose choices changed,
 * are dropped; names and prices follow the menu. Old carts (a visit hours ago) start empty.
 */
export function loadCart(code: string, menu: MenuDish[]): Cart {
    const saved = loadDraft<Cart>(storageKey(code));
    if (!saved || !Array.isArray(saved.lines) || Date.now() - (saved.saved_at ?? 0) > KEEP_MS) return emptyCart();
    const dishes = new Map(menu.map((d) => [d.id, d]));
    const lines = saved.lines.flatMap((l) => {
        const dish = dishes.get(l.item_id);
        const known = dish?.options.flatMap((o) => o.values.map((v) => v.id)) ?? [];
        if (!dish || dish.sold_out || !l.option_ids.every((id) => known.includes(id)) || missingChoices(dish, l.option_ids).length) return [];
        const names = dish.options
            .flatMap((o) => o.values)
            .filter((v) => l.option_ids.includes(v.id))
            .map((v) => v.name);
        return [{ ...l, name: dish.name, option_names: names, unit: unitPrice(dish, l.option_ids) }];
    });
    const changed = lines.length !== saved.lines.length || lines.some((l, i) => l.unit !== saved.lines[i].unit);
    return { client_ref: changed ? null : saved.client_ref, lines, saved_at: saved.saved_at, editing: saved.editing ?? null };
}

export function saveCart(code: string, cart: Cart): void {
    if (cart.lines.length || cart.editing) saveDraft(storageKey(code), cart);
    else clearDraft(storageKey(code));
}

/** Called on the order page: the cart that became this order is done. */
export function settleCart(code: string, clientRef: string): void {
    const saved = loadDraft<Cart>(storageKey(code));
    if (saved?.client_ref === clientRef || saved?.editing?.ref === clientRef) clearDraft(storageKey(code));
}

// Orders sent from this phone at this table, newest first, to find them again from the menu.
const ordersKey = (code: string) => `koki-pesanan:${code}`;
export type SentOrder = { ref: string; at: number };

export function rememberOrder(code: string, ref: string): void {
    const kept = sentOrders(code).filter((o) => o.ref !== ref);
    saveDraft(ordersKey(code), [{ ref, at: Date.now() }, ...kept].slice(0, 10));
}

export function sentOrders(code: string): SentOrder[] {
    const list = loadDraft<SentOrder[]>(ordersKey(code));
    return Array.isArray(list) ? list.filter((o) => Date.now() - o.at < 12 * 60 * 60 * 1000) : [];
}

/** Rp196.900 */
export const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');

/** Prices on the menu are in thousands like the printed menu: 203, or 196,9. */
export const ribu = (n: number) => (n / 1000).toLocaleString('id-ID', { maximumFractionDigits: 1 });
