<?php

namespace App\Recipes;

use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Recipe;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts a recipe book (tools/resep/baca_resep.py) into an outlet, or into the tenant's central kitchen when there is
 * no outlet. The file is the standard: lines are replaced, and recipes no longer in it are removed. What back office
 * set on a recipe (menu, options, kind, version, yield) stays once it reviewed it.
 *
 * Read from the file:
 * - kind: central kitchen = produksi; in an outlet, olahan when another recipe uses it ("MIX VEGIE GR" uses MIX
 *   VEGIE) or its sheet is a sauce/condiment sheet, else menu;
 * - version: "Side dish lama" is inactive when the book also has "Side dish baru";
 * - yield: the HASIL row, or a note such as "UNTUK 18 PORSI";
 * - menu: the outlet's menu whose name the recipe name starts with (or nearly, for typos), and the choices of that
 *   menu written in the recipe or its ingredients (Saus Black Pepper from "BLACKPEPPER SAUCE ML").
 */
class ImportRecipes
{
    private const OLAHAN_SHEET = '/SAUCE|SAUS|CONDIMENT|BUMBU/i';

    /** @return array{created: int, updated: int, removed: int} */
    public function import(array $book, ?Outlet $outlet): array
    {
        $recipes = array_values(array_filter($book['recipes'] ?? [], fn ($r) => ! empty($r['lines'])));
        $hasNewVersion = collect($recipes)->contains(fn ($r) => str_ends_with(strtolower((string) ($r['variant'] ?? '')), 'baru'));
        $used = collect($recipes)->flatMap(fn ($r) => array_map(fn ($l) => Names::base(Names::key((string) $l['name'])), $r['lines']))->flip();
        $usedBy = fn (string $name) => collect(Names::bases($name))->contains(fn ($base) => $used->has($base));
        $menu = $outlet ? MenuItem::where('outlet_id', $outlet->id)->where('active', true)->get() : collect();

        return DB::transaction(function () use ($recipes, $book, $outlet, $hasNewVersion, $usedBy, $menu) {
            $existing = Recipe::where('outlet_id', $outlet?->id)->get()->keyBy('source_key')->toBase();
            $count = ['created' => 0, 'updated' => 0, 'removed' => 0];
            $occurrence = [];
            $kept = [];
            foreach ($recipes as $r) {
                $name = mb_substr(trim((string) $r['name']), 0, 255);
                $sheet = mb_substr(trim((string) ($r['sheet'] ?? '')), 0, 255);
                $variant = ($r['variant'] ?? null) ? mb_substr((string) $r['variant'], 0, 40) : null;
                $place = "{$sheet}|{$variant}|{$name}";
                $occurrence[$place] = ($occurrence[$place] ?? 0) + 1;
                $key = sha1("{$place}|{$occurrence[$place]}");
                $kept[] = $key;

                $fromFile = [
                    'source_file' => $book['file'] ?? null, 'sheet' => $sheet, 'name' => $name, 'variant' => $variant,
                    'note' => ($r['note'] ?? null) ? mb_substr((string) $r['note'], 0, 500) : null,
                ];
                [$yieldQty, $yieldUnit] = $this->yield($r);
                [$menuId, $options] = $this->menu($r, $menu);
                $choices = [
                    'kind' => ! $outlet ? 'produksi' : ($usedBy($name) || preg_match(self::OLAHAN_SHEET, $sheet) ? 'olahan' : 'menu'),
                    'active' => ! ($hasNewVersion && str_ends_with(strtolower((string) $variant), 'lama')),
                    'yield_qty' => $yieldQty, 'yield_unit' => $yieldUnit, 'menu_item_id' => $menuId, 'menu_options' => $options,
                ];

                $recipe = $existing->get($key);
                if ($recipe) {
                    $recipe->update($recipe->reviewed_at ? $fromFile : $fromFile + $choices);
                    $recipe->lines()->delete();
                    $count['updated']++;
                } else {
                    $recipe = Recipe::create(['outlet_id' => $outlet?->id, 'source_key' => $key] + $fromFile + $choices);
                    $count['created']++;
                }
                $recipe->lines()->createMany(array_map(fn ($l, $i) => [
                    'position' => $i,
                    'name' => mb_substr(trim((string) $l['name']), 0, 255),
                    'qty' => is_numeric($l['qty'] ?? null) ? $l['qty'] : null,
                    'unit' => ($l['unit'] ?? null) ? mb_substr((string) $l['unit'], 0, 30) : null,
                    'section' => ($l['section'] ?? null) ? mb_substr((string) $l['section'], 0, 60) : null,
                    'note' => ($l['note'] ?? null) ? mb_substr((string) $l['note'], 0, 200) : null,
                ], $r['lines'], array_keys($r['lines'])));
            }
            foreach ($existing->except($kept) as $gone) {
                $gone->delete();
                $count['removed']++;
            }

            return $count;
        });
    }

    /** @return array{0: float|null, 1: string|null} */
    private function yield(array $recipe): array
    {
        $qty = $recipe['yield']['qty'] ?? null;
        if (is_numeric($qty) && $qty > 0) {
            return [(float) $qty, Units::normalize($recipe['yield']['unit'] ?? null) ?? 'porsi'];
        }
        if (preg_match('/UNTUK\s+(\d+(?:[.,]\d+)?)\s*(PORSI|PCS|PACK|BUNGKUS|EKOR|BUTIR|POTONG)\b/i', (string) ($recipe['note'] ?? ''), $m)) {
            return [(float) str_replace(',', '.', $m[1]), Units::normalize($m[2])];
        }

        return [null, null];
    }

    /**
     * The outlet's menu the recipe makes, and the menu's choices the recipe names.
     *
     * @param  Collection<int, MenuItem>  $menu
     * @return array{0: int|null, 1: array<int, int>|null}
     */
    private function menu(array $recipe, Collection $menu): array
    {
        $name = (string) $recipe['name'];
        $segments = array_map(fn ($s) => Names::key(preg_replace('/\s*\([^)]*\)\s*$/', '', $s)), explode(' · ', $name));
        $best = null;
        $bestScore = 0;
        foreach ($menu as $item) {
            $menuKey = Names::key($item->name);
            if ($menuKey === '') {
                continue;
            }
            foreach ($segments as $segment) {
                similar_text($segment, $menuKey, $similar);
                $score = match (true) {
                    $segment === $menuKey => 100,
                    str_starts_with($segment, $menuKey.' ') => 90,
                    $similar >= 85 => $similar,
                    default => 0,
                };
                if ($score > $bestScore || ($score > 0 && $score === $bestScore && strlen($menuKey) > strlen(Names::key($best->name)))) {
                    [$best, $bestScore] = [$item, $score];
                }
            }
        }
        if (! $best) {
            return [null, null];
        }

        $text = $name.' '.implode(' ', array_map(fn ($l) => $l['name'], $recipe['lines']));
        $options = [];
        foreach ($best->options ?? [] as $group) {
            if (($group['display_type'] ?? null) === 'multi') {
                continue;
            }
            $hits = array_values(array_filter($group['values'] ?? [], fn ($v) => Names::mentions($text, (string) $v['name'])));
            if (count($hits) === 1) {
                $options[] = (int) $hits[0]['id'];
            }
        }

        return [$best->id, $options ?: null];
    }
}
