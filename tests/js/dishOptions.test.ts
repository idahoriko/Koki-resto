// A dish's choices on the menu forms: groups and values follow the shared list's order, and edits never change the
// selection they start from.
import { attach, copy, detach, incomplete, optionsError, ordered, setExtra, toggle, type LibraryGroup, type PickedGroup } from '@/lib/dishOptions';
import { describe, expect, it } from 'vitest';

const library: LibraryGroup[] = [
    {
        id: 1,
        name: 'Kematangan',
        multi: false,
        values: [
            { id: 11, name: 'Medium' },
            { id: 12, name: 'Well Done' },
        ],
    },
    {
        id: 2,
        name: 'Catatan',
        multi: true,
        values: [
            { id: 21, name: 'Saus dipisah' },
            { id: 22, name: 'Tanpa sayur' },
        ],
    },
];

describe('dish choices', () => {
    it('keeps the list order for groups and values', () => {
        const picked: PickedGroup[] = [
            { group_id: 2, values: [{ value_id: 22, extra: 0 }] },
            {
                group_id: 1,
                values: [
                    { value_id: 12, extra: 0 },
                    { value_id: 11, extra: 5000 },
                ],
            },
            { group_id: 99, values: [{ value_id: 1, extra: 0 }] },
        ];

        expect(ordered(picked, library)).toEqual([
            {
                group_id: 1,
                values: [
                    { value_id: 11, extra: 5000 },
                    { value_id: 12, extra: 0 },
                ],
            },
            { group_id: 2, values: [{ value_id: 22, extra: 0 }] },
        ]);
    });

    it('attaches a group with all its values, once', () => {
        const once = attach([], library[1]);

        expect(once).toEqual([
            {
                group_id: 2,
                values: [
                    { value_id: 21, extra: 0 },
                    { value_id: 22, extra: 0 },
                ],
            },
        ]);
        expect(attach(once, library[1])).toBe(once);
        expect(detach(once, 2)).toEqual([]);
    });

    it('ticks values and sets whole extra prices without changing the original', () => {
        const start = attach([], library[0]);
        const unticked = toggle(start, 1, 12);
        const priced = setExtra(toggle(unticked, 1, 12), 1, 12, 7499.6);

        expect(unticked[0].values).toEqual([{ value_id: 11, extra: 0 }]);
        expect(incomplete(toggle(unticked, 1, 11))).toBe(true);
        expect(priced[0].values).toContainEqual({ value_id: 12, extra: 7500 });
        expect(setExtra(priced, 1, 12, -10)[0].values).toContainEqual({ value_id: 12, extra: 0 });
        expect(start[0].values).toHaveLength(2);
    });

    it('copies another dish deeply', () => {
        const source = attach([], library[0]);
        const copied = copy(source);
        copied[0].values[0].extra = 1000;

        expect(source[0].values[0].extra).toBe(0);
    });

    it('finds the first error about the choices', () => {
        expect(optionsError({ name: 'x', 'options.0.values': 'Centang minimal satu.' })).toBe('Centang minimal satu.');
        expect(optionsError({ name: 'x' })).toBeUndefined();
    });
});
