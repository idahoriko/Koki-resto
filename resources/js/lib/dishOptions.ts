// The choices a dish offers, picked from the tenant's shared list (Pilihan menu): which groups (doneness, sauce,
// quick notes), which of their values, and each value's extra price as the menu shows it. The server keeps the list's
// order and works out prices before tax; these helpers only edit the form's selection, never in place.

export type LibraryValue = { id: number; name: string };
export type LibraryGroup = { id: number; name: string; multi: boolean; values: LibraryValue[] };
export type PickedValue = { value_id: number; extra: number };
export type PickedGroup = { group_id: number; values: PickedValue[] };

/** The selection in the list's order: groups by the list, values by their group. Ids no longer listed are dropped. */
export function ordered(selection: PickedGroup[], library: LibraryGroup[]): PickedGroup[] {
    return library.flatMap((group) => {
        const pick = selection.find((p) => p.group_id === group.id);
        if (!pick) return [];
        const values = group.values.flatMap((v) => pick.values.filter((p) => p.value_id === v.id));
        return [{ group_id: group.id, values }];
    });
}

/** A group put on the dish with all its values and no extra price; the form unticks what the dish does not offer. */
export function attach(selection: PickedGroup[], group: LibraryGroup): PickedGroup[] {
    if (selection.some((p) => p.group_id === group.id)) return selection;
    return [...selection, { group_id: group.id, values: group.values.map((v) => ({ value_id: v.id, extra: 0 })) }];
}

export function detach(selection: PickedGroup[], groupId: number): PickedGroup[] {
    return selection.filter((p) => p.group_id !== groupId);
}

/** A value ticked (without an extra price) or unticked. */
export function toggle(selection: PickedGroup[], groupId: number, valueId: number): PickedGroup[] {
    return selection.map((p) => {
        if (p.group_id !== groupId) return p;
        const on = p.values.some((v) => v.value_id === valueId);
        return { ...p, values: on ? p.values.filter((v) => v.value_id !== valueId) : [...p.values, { value_id: valueId, extra: 0 }] };
    });
}

/** A ticked value's extra price, a whole rupiah amount from 0. */
export function setExtra(selection: PickedGroup[], groupId: number, valueId: number, extra: number): PickedGroup[] {
    const amount = Number.isFinite(extra) ? Math.max(0, Math.round(extra)) : 0;
    return selection.map((p) =>
        p.group_id !== groupId ? p : { ...p, values: p.values.map((v) => (v.value_id === valueId ? { ...v, extra: amount } : v)) },
    );
}

/** Another dish's choices, for a new dish or to start from. */
export function copy(selection: PickedGroup[]): PickedGroup[] {
    return selection.map((p) => ({ group_id: p.group_id, values: p.values.map((v) => ({ ...v })) }));
}

/** A group with nothing ticked: the server refuses it, so the form says so first. */
export function incomplete(selection: PickedGroup[]): boolean {
    return selection.some((p) => !p.values.length);
}

/** The first validation error about the choices (options, options.0.values, ...), to show under the choices. */
export function optionsError(errors: Record<string, string>): string | undefined {
    return Object.entries(errors).find(([key]) => key === 'options' || key.startsWith('options.'))?.[1];
}
