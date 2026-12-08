<?php

namespace App\Ordering;

use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Odoo\Sync\SyncMenu;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The choices a dish offers, picked from the tenant's shared list (OptionGroup, OptionValue: Odoo no-variant
 * attributes). A selection is kept as [group id => [value id => extra price as the menu shows it]], in the order of
 * the list (groups by their order, values by their group's), which is also the order written to Odoo.
 *
 * Used by MenuEditor for the outlet manager's Kelola menu and back office's Menu page: the dish's current choices are
 * matched with the list through the Odoo value id SyncMenu copies (attribute_value_id), or the value's name.
 */
final class DishOptions
{
    /** @var Collection<int, OptionGroup>|null */
    private ?Collection $library = null;

    /** @return Collection<int, OptionGroup> the groups in use with their values, keyed by id, in the list's order */
    public function library(): Collection
    {
        return $this->library ??= OptionGroup::where('active', true)->with('values')->orderBy('sequence')->orderBy('id')->get()->keyBy('id');
    }

    /** The list for the dish forms. */
    public function forPage(): array
    {
        return $this->library()->map(fn (OptionGroup $g) => [
            'id' => $g->id,
            'name' => $g->name,
            'multi' => $g->multi,
            'values' => $g->values->map(fn (OptionValue $v) => ['id' => $v->id, 'name' => $v->name])->all(),
        ])->values()->all();
    }

    /** A dish's choices for its form, and whether all of them are in the list (else they cannot be changed here yet). */
    public function forItem(MenuItem $item): array
    {
        $current = $this->current($item);

        return [
            'option_groups' => collect($current ?? [])->map(fn (array $values, int $group) => [
                'group_id' => $group,
                'values' => collect($values)->map(fn (int $extra, int $value) => ['value_id' => $value, 'extra' => $extra])->values()->all(),
            ])->values()->all(),
            'options_known' => $current !== null,
        ];
    }

    /** @return array<int, array<int, int>>|null the dish's choices as a selection; null when one is not in the list */
    public function current(MenuItem $item): ?array
    {
        $selection = [];
        foreach ($item->options ?? [] as $option) {
            $group = $this->library()->first(fn (OptionGroup $g) => $g->odoo_attribute_id === (int) $option['attribute_id']);
            if (! $group) {
                return null;
            }
            foreach ($option['values'] as $v) {
                $value = ! empty($v['attribute_value_id'])
                    ? $group->values->firstWhere('odoo_value_id', (int) $v['attribute_value_id'])
                    : $group->values->first(fn (OptionValue $x) => mb_strtolower($x->name) === mb_strtolower($v['name']));
                if (! $value) {
                    return null;
                }
                $selection[$group->id][$value->id] = (int) round((float) ($v['display_extra'] ?? 0));
            }
        }

        return $this->ordered($selection);
    }

    /**
     * The selection sent by a form ([{group_id, values: [{value_id, extra}]}], validated by MenuEditor), checked
     * against the tenant's list: an unknown group or a value of another group is refused.
     *
     * @return array<int, array<int, int>>
     */
    public function resolve(array $input): array
    {
        $selection = [];
        foreach ($input as $g) {
            $group = $this->library()->get((int) $g['group_id'])
                ?? throw ValidationException::withMessages(['options' => 'Kelompok pilihan tidak ditemukan. Muat ulang halaman lalu coba lagi.']);
            if (isset($selection[$group->id])) {
                throw ValidationException::withMessages(['options' => "{$group->name} terpasang dua kali."]);
            }
            foreach ($g['values'] as $v) {
                $value = $group->values->firstWhere('id', (int) $v['value_id'])
                    ?? throw ValidationException::withMessages(['options' => "Isi {$group->name} tidak ditemukan. Muat ulang halaman lalu coba lagi."]);
                $selection[$group->id][$value->id] = (int) $v['extra'];
            }
        }

        return $this->ordered($selection);
    }

    /**
     * What changed, in words: "+Saus (Mushroom, BBQ)", "−Ukuran", "Kematangan −Well Done +Rare",
     * "Ukuran Reguler +Rp 23.000 → +Rp 25.000". Empty when nothing did (the order of values aside).
     */
    public function diff(array $before, array $after): string
    {
        $parts = [];
        foreach ($this->library() as $id => $group) {
            $was = $before[$id] ?? null;
            $is = $after[$id] ?? null;
            if ($was === null && $is === null) {
                continue;
            }
            if ($was === null) {
                $parts[] = "+{$group->name} (".implode(', ', $this->valueTexts($group, $is)).')';

                continue;
            }
            if ($is === null) {
                $parts[] = "−{$group->name}";

                continue;
            }
            $bits = [];
            foreach ($group->values as $value) {
                $b = $was[$value->id] ?? null;
                $a = $is[$value->id] ?? null;
                $bits[] = match (true) {
                    $b === null && $a === null, $a === $b => null,
                    $b === null => "+{$value->name}".($a ? ' '.self::plus($a) : ''),
                    $a === null => "−{$value->name}",
                    default => "{$value->name} ".self::plus($b).' → '.self::plus($a),
                };
            }
            if ($bits = array_filter($bits)) {
                $parts[] = $group->name.' '.implode(' ', $bits);
            }
        }

        return implode(', ', $parts);
    }

    /** An extra price the manager sets needs approval: a changed one, or a value added with one (not a removal). */
    public function extrasChanged(array $before, array $after): bool
    {
        foreach ($after as $group => $values) {
            foreach ($values as $value => $extra) {
                $was = $before[$group][$value] ?? null;
                if ($was === null ? $extra !== 0 : $was !== $extra) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The selection for the Submission and MenuChangeWriter, with Odoo ids and extra prices before tax (as Odoo keeps
     * price_extra), worked out with the dish's taxes like its price.
     *
     * @return list<array{attribute_id: int, name: string, multi: bool, values: list<array{value_id: int, name: string, extra: int|float, display_extra: int}>}>
     */
    public function payload(array $selection, array $taxes, bool $taxIncluded): array
    {
        $out = [];
        foreach ($selection as $id => $values) {
            $group = $this->library()[$id];
            $out[] = [
                'attribute_id' => $group->odoo_attribute_id,
                'name' => $group->name,
                'multi' => $group->multi,
                'values' => collect($values)->map(fn (int $extra, int $value) => [
                    'value_id' => $group->values->firstWhere('id', $value)->odoo_value_id,
                    'name' => $group->values->firstWhere('id', $value)->name,
                    'extra' => Money::clean(SyncMenu::beforeTax($extra, $taxes, $taxIncluded)),
                    'display_extra' => $extra,
                ])->values()->all(),
            ];
        }

        return $out;
    }

    /** A payload's choices in words: "Kematangan: Medium, Well Done · Ukuran: Reguler +Rp 20.000". */
    public static function describe(array $options): string
    {
        if (! $options) {
            return 'tanpa pilihan';
        }

        return implode(' · ', array_map(fn (array $o) => $o['name'].': '.implode(', ', array_map(
            fn (array $v) => $v['name'].(($v['display_extra'] ?? 0) ? ' '.self::plus((int) $v['display_extra']) : ''),
            $o['values'],
        )), $options));
    }

    /** @return array<int, array<int, int>> the selection in the list's order */
    private function ordered(array $selection): array
    {
        $out = [];
        foreach ($this->library() as $id => $group) {
            if (! isset($selection[$id])) {
                continue;
            }
            foreach ($group->values as $value) {
                if (array_key_exists($value->id, $selection[$id])) {
                    $out[$id][$value->id] = $selection[$id][$value->id];
                }
            }
        }

        return $out;
    }

    private function valueTexts(OptionGroup $group, array $values): array
    {
        return $group->values->filter(fn (OptionValue $v) => array_key_exists($v->id, $values))
            ->map(fn (OptionValue $v) => $v->name.($values[$v->id] ? ' '.self::plus($values[$v->id]) : ''))->values()->all();
    }

    private static function plus(int $n): string
    {
        return '+'.MenuEditor::rupiah($n);
    }
}
