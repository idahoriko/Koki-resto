<?php

namespace App\Recipes;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\RecipeLine;
use Illuminate\Support\Collection;

/**
 * The recipes of one outlet (or the central kitchen) priced together, so a sauce made in the outlet is priced once
 * and used by every dish that has it.
 *
 * An ingredient line is, in this order: back office's match (Pencocokan bahan: a product, an olahan recipe, or not
 * costed); the product of the same name (the outlet's own copy first); a recipe of the same outlet whose name, or
 * the last part of it, the line starts with ("MIX VEGIE GR" = MIX VEGIE); the one product named like the line without
 * units and pack sizes ("JAMUR KANCING GR" = JAMUR KANCING KG), among those the line's unit converts to; else
 * unmatched. Its amount is converted to the product's unit, or to the olahan's yield unit, and priced per unit.
 */
class RecipeBook
{
    /** @var array<string, Recipe> */
    private array $byBase = [];

    /** @var array<string, array<int, Product>> */
    private array $productsByKey = [];

    /** @var array<string, array<string, true>> base key => product keys */
    private array $productKeysByBase = [];

    /** @var array<int, array> */
    private array $totals = [];

    /** @var array<int, true> */
    private array $pricing = [];

    /**
     * @param  Collection<int, Recipe>  $recipes
     * @param  Collection<string, RecipeIngredient>  $matches
     * @param  Collection<int, Product>  $products
     */
    public function __construct(
        public readonly ?Outlet $outlet,
        public readonly Collection $recipes,
        private readonly Collection $matches,
        Collection $products,
    ) {
        // An active recipe wins over an old version, and an olahan over a dish of the same name.
        $rank = fn (Recipe $r) => ($r->active ? 0 : 2) + ($r->kind === 'menu' ? 1 : 0);
        $ranked = $recipes->sortBy($rank);
        foreach ($ranked as $recipe) {
            $this->byBase[Names::base(Names::key($recipe->name))] ??= $recipe;
        }
        // Then each part of a joined name, for what is made in the outlet ("SAUCE SALMON · SAUS LEMON").
        foreach ($ranked->where('kind', '!=', 'menu') as $recipe) {
            foreach (Names::bases($recipe->name) as $base) {
                $this->byBase[$base] ??= $recipe;
            }
        }
        foreach ($products as $product) {
            $key = Names::key($product->name);
            $this->productsByKey[$key][] = $product;
            $this->productKeysByBase[Names::base($key)][$key] = true;
        }
    }

    /**
     * HPP of a recipe: per batch (total), per unit of its yield, its lines, and for a dish its menu price and food
     * cost %; for the central kitchen, the product it makes and what outlets pay for that product.
     */
    public function cost(Recipe $recipe): array
    {
        $priced = $this->total($recipe);
        [$yieldQty, $yieldUnit, $estimated] = $this->yieldOf($recipe);
        $perUnit = $yieldQty > 0 ? round($priced['total'] / $yieldQty, 4) : null;
        $warnings = $priced['warnings'];
        if ($estimated) {
            array_unshift($warnings, 'Hasil resep belum diisi: diperkirakan dari jumlah bahan ('.Units::number($yieldQty).' '.Units::label($yieldUnit).').');
        }
        $price = $this->price($recipe);

        return [
            'total' => $priced['total'],
            'yield_qty' => $yieldQty,
            'yield_unit' => $yieldUnit,
            'yield_label' => Units::number($yieldQty).' '.Units::label($yieldUnit),
            'yield_estimated' => $estimated,
            'per_unit' => $perUnit,
            'complete' => $priced['complete'],
            'issues' => count(array_filter($priced['lines'], fn ($l) => $l['issue'] !== null)),
            'warnings' => array_values(array_unique($warnings)),
            'lines' => $priced['lines'],
            'price' => $price,
            'food_cost_pct' => $price && $perUnit !== null && Units::counted($yieldUnit) ? round($perUnit / $price * 100, 1) : null,
            'output' => $recipe->kind === 'produksi' ? $this->output($recipe, $perUnit, $yieldUnit) : null,
        ];
    }

    /** Line names of this book that match nothing yet. @return array<int, string> */
    public function unmatched(): array
    {
        $names = [];
        foreach ($this->recipes->where('active', true) as $recipe) {
            foreach ($this->total($recipe)['lines'] as $line) {
                if ($line['source'] === 'missing') {
                    $names[Names::key($line['name'])] = true;
                }
            }
        }

        return array_keys($names);
    }

    /** What the ingredient line resolves to, without amounts: [source, product|recipe|null, match|null]. */
    public function resolve(string $name, ?Recipe $within = null, ?string $unit = null): array
    {
        $key = Names::key($name);
        $match = $this->matches->get($key);
        if ($match?->ignored) {
            return ['ignored', null, $match];
        }
        if ($match?->product) {
            return ['product', $match->product, $match];
        }
        if ($match?->recipe_key) {
            $sub = $this->byBase[Names::base(Names::key($match->recipe_key))] ?? null;

            return $sub ? ['olahan', $sub, $match] : ['missing', null, $match];
        }
        if ($product = $this->product($key)) {
            return ['product', $product, null];
        }
        $sub = $this->byBase[Names::base($key)] ?? null;
        if ($sub && $sub->id !== $within?->id) {
            return ['olahan', $sub, null];
        }
        if ($product = $this->productByBase(Names::base($key), Units::normalize($unit))) {
            return ['product', $product, null];
        }

        return ['missing', null, null];
    }

    /** @return array{total: float, complete: bool, warnings: array<int, string>, lines: array<int, array>} */
    private function total(Recipe $recipe): array
    {
        if (isset($this->totals[$recipe->id])) {
            return $this->totals[$recipe->id];
        }
        $this->pricing[$recipe->id] = true;
        $lines = [];
        $warnings = [];
        foreach ($recipe->lines as $line) {
            $lines[] = $priced = $this->line($line, $recipe);
            if ($priced['warning']) {
                $warnings[] = $priced['warning'];
            }
        }
        unset($this->pricing[$recipe->id]);

        return $this->totals[$recipe->id] = [
            'total' => round(array_sum(array_column($lines, 'cost')), 2),
            'complete' => ! collect($lines)->contains(fn ($l) => $l['issue'] !== null),
            'warnings' => $warnings,
            'lines' => $lines,
        ];
    }

    private function line(RecipeLine $line, Recipe $recipe): array
    {
        [$source, $target, $match] = $this->resolve($line->name, $recipe, $line->unit);
        $entry = [
            'id' => $line->id, 'name' => $line->name, 'qty' => $line->qty !== null ? (float) $line->qty : null, 'unit' => $line->unit,
            'section' => $line->section, 'note' => $line->note, 'source' => $source, 'target' => null, 'target_id' => null,
            'target_qty' => null, 'target_unit' => null, 'unit_cost' => null, 'cost' => 0.0, 'issue' => null, 'warning' => null,
            'matched_by' => $match ? 'back_office' : 'otomatis',
        ];
        if ($target) {
            [$entry['target'], $entry['target_id']] = [$target->name, $target->id];
        }
        $unit = Units::normalize($line->unit);

        if ($source === 'missing') {
            $entry['issue'] = 'Bahan belum dicocokkan dengan produk Odoo.';
        } elseif ($source === 'product') {
            $productUnit = Units::normalize($target->uom) ?? 'pcs';
            $unit ??= $match?->factor_unit ?? $productUnit;
            $entry['target_unit'] = Units::label($productUnit);
            if ($match?->factor && $match->factor_unit) {
                $ratio = Units::ratio($unit, $match->factor_unit);
                $ratio = $ratio ? [$ratio[0] * $match->factor, $ratio[1]] : null;
            } else {
                $ratio = Units::ratio($unit, $productUnit);
            }
            $entry['unit_cost'] = $this->outlet ? $target->costFor($this->outlet) : (float) $target->unit_cost;
            if (! $ratio) {
                $entry['issue'] = 'Satuan '.Units::label($unit).' tidak bisa diubah ke '.Units::label($productUnit).': isi "per satuan" di Pencocokan bahan.';
            } elseif ($entry['qty'] !== null) {
                $entry['target_qty'] = round($entry['qty'] * $ratio[0], 6);
                $entry['cost'] = round($entry['qty'] * $ratio[0] * $entry['unit_cost'], 2);
                if ($ratio[1]) {
                    $entry['warning'] = "{$line->name}: gram dianggap sama dengan mililiter.";
                }
            }
            if ($entry['unit_cost'] <= 0) {
                $entry['warning'] = "{$line->name}: biaya {$target->name} di Odoo masih Rp0.";
            }
        } elseif ($source === 'olahan') {
            if (isset($this->pricing[$target->id])) {
                $entry['issue'] = "Olahan {$target->name} memakai resep ini juga.";
            } else {
                $sub = $this->total($target);
                [$yieldQty, $yieldUnit, $estimated] = $this->yieldOf($target, $unit);
                $unit ??= $yieldUnit;
                $ratio = Units::ratio($unit, $yieldUnit);
                $entry['target_unit'] = Units::label($yieldUnit);
                $entry['unit_cost'] = $yieldQty > 0 ? round($sub['total'] / $yieldQty, 4) : 0.0;
                if (! $ratio) {
                    $entry['issue'] = 'Satuan '.Units::label($unit).' tidak bisa diubah ke hasil olahan ('.Units::label($yieldUnit).'): isi hasil olahan dalam satuan yang sama.';
                } elseif (! $sub['complete']) {
                    $entry['issue'] = "Olahan {$target->name} belum lengkap.";
                }
                if ($ratio && $entry['qty'] !== null) {
                    $entry['target_qty'] = round($entry['qty'] * $ratio[0], 6);
                    $entry['cost'] = $yieldQty > 0 ? round($entry['qty'] * $ratio[0] * $sub['total'] / $yieldQty, 2) : 0.0;
                }
                if ($estimated) {
                    $entry['warning'] = "{$line->name}: hasil olahan masih perkiraan.";
                } elseif ($ratio[1] ?? false) {
                    $entry['warning'] = "{$line->name}: gram dianggap sama dengan mililiter.";
                }
            }
        }
        if ($entry['qty'] === null && $source !== 'ignored') {
            [$entry['issue'], $entry['cost']] = ['Jumlah tidak terbaca.', 0.0];
        }

        return $entry;
    }

    /**
     * A recipe's yield: as set (HASIL row or back office), one portion for a dish, else estimated: one of the unit
     * the using line counts in (porsi, pcs), or the weight of its ingredients.
     *
     * @return array{0: float, 1: string, 2: bool}
     */
    private function yieldOf(Recipe $recipe, ?string $usedIn = null): array
    {
        if ($recipe->yield_qty > 0 && $recipe->yield_unit) {
            return [(float) $recipe->yield_qty, $recipe->yield_unit, false];
        }
        if ($recipe->kind === 'menu') {
            return [1.0, 'porsi', false];
        }
        if ($usedIn !== null && Units::grams($usedIn) === null) {
            return [1.0, $usedIn, true];
        }
        $grams = 0.0;
        foreach ($recipe->lines as $line) {
            $size = Units::grams((string) Units::normalize($line->unit));
            $grams += $size !== null && $line->qty !== null ? (float) $line->qty * $size : 0;
        }

        return $grams > 0 ? [round($grams, 4), 'g', true] : [1.0, 'porsi', true];
    }

    /** The menu price before tax with the recipe's choices; null without a menu. */
    private function price(Recipe $recipe): ?float
    {
        $item = $recipe->menuItem;
        if (! $item || $recipe->kind === 'produksi') {
            return null;
        }
        $chosen = array_flip(array_map('intval', $recipe->menu_options ?? []));
        $extra = 0.0;
        foreach ($item->options ?? [] as $group) {
            foreach ($group['values'] ?? [] as $value) {
                $extra += isset($chosen[(int) $value['id']]) ? (float) ($value['price_extra'] ?? 0) : 0;
            }
        }

        return (float) $item->price + $extra;
    }

    /** The product the central kitchen makes (same name) and what the outlets' companies pay for one unit of it. */
    private function output(Recipe $recipe, ?float $perUnit, string $yieldUnit): ?array
    {
        $product = $this->product(Names::key($recipe->name));
        if (! $product) {
            return null;
        }
        $unit = Units::normalize($product->uom) ?? 'pcs';
        $ratio = Units::ratio($yieldUnit, $unit);
        $costs = array_filter(array_map('floatval', $product->costs ?? []));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'unit' => Units::label($unit),
            'hpp' => $ratio && $perUnit !== null ? round($perUnit / $ratio[0], 2) : null,
            'outlet_cost' => $costs ? round(array_sum($costs) / count($costs), 2) : (float) $product->unit_cost,
        ];
    }

    /**
     * The product named like an ingredient once units and pack sizes are left out of both, when there is one: of
     * several, those the line's unit converts to without guessing (grams to the kilo product, not the piece one).
     */
    private function productByBase(string $base, ?string $unit): ?Product
    {
        $keys = array_keys($this->productKeysByBase[$base] ?? []);
        if (count($keys) > 1 && $unit !== null) {
            $keys = array_values(array_filter($keys, function (string $key) use ($unit) {
                $ratio = Units::ratio($unit, Units::normalize($this->productsByKey[$key][0]->uom) ?? 'pcs');

                return $ratio !== null && ! $ratio[1];
            }));
        }

        return count($keys) === 1 ? $this->product($keys[0]) : null;
    }

    /** The product of this name, the outlet's own copy first. */
    private function product(string $key): ?Product
    {
        $candidates = $this->productsByKey[$key] ?? [];
        if (! $candidates) {
            return null;
        }
        $company = $this->outlet?->odoo_company_id;
        foreach ($candidates as $product) {
            if ($company && in_array((int) $company, array_map('intval', $product->odoo_company_ids ?? []), true)) {
                return $product;
            }
        }

        return $candidates[0];
    }
}
