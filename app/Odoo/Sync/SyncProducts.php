<?php

namespace App\Odoo\Sync;

use App\Models\Outlet;
use App\Models\Product;
use App\Odoo\OdooGateway;
use Illuminate\Support\Facades\DB;

/**
 * Copies the tenant's stocked Odoo products (is_storable) into products: name, unit, category, whether
 * it can be bought, which outlet companies may use it, and its cost per company.
 *
 * Each outlet company is read on its own: Odoo's multi-company rules decide what an outlet may use, and
 * standard_price is company-dependent, so the same product costs differently per outlet. The parent company
 * (PT Koki) is read too, for the fallback cost of an outlet that has none yet. Products that disappear from
 * Odoo are switched off, never deleted: past inputs point at them. Run inside the tenant.
 */
class SyncProducts
{
    public function __construct(private OdooGateway $odoo) {}

    /** @return int number of active products after the sync */
    public function forTenant(): int
    {
        $companies = Outlet::whereNotNull('odoo_company_id')->distinct()->orderBy('odoo_company_id')->pluck('odoo_company_id')
            ->map(fn ($id) => (int) $id)->all();

        if (! $companies) {
            return 0;
        }

        $found = [];
        foreach ($companies as $company) {
            foreach ($this->storable($company, ['display_name', 'uom_id', 'categ_id', 'purchase_ok', 'standard_price']) as $row) {
                $id = (int) $row['id'];
                $found[$id] ??= [
                    'name' => self::name($row['display_name']),
                    'uom' => is_array($row['uom_id']) ? (string) $row['uom_id'][1] : '',
                    'category' => self::category($row['categ_id']),
                    'purchasable' => (bool) $row['purchase_ok'],
                    'companies' => [],
                    'costs' => [],
                ];
                $found[$id]['companies'][] = $company;
                if ((float) $row['standard_price'] > 0) {
                    $found[$id]['costs'][$company] = (float) $row['standard_price'];
                }
            }
        }

        // An empty answer is far more likely a setup problem than a real empty catalog: keep what staff use.
        if (! $found) {
            return 0;
        }

        $parentCost = [];
        foreach ($this->parents($companies) as $parent) {
            foreach ($this->storable($parent, ['standard_price']) as $row) {
                $parentCost[(int) $row['id']] = max($parentCost[(int) $row['id']] ?? 0, (float) $row['standard_price']);
            }
        }

        $now = now();
        DB::transaction(function () use ($found, $parentCost, $now) {
            foreach ($found as $odooId => $p) {
                $fallback = ($parentCost[$odooId] ?? 0) ?: ($p['costs'] ? array_sum($p['costs']) / count($p['costs']) : 0);

                Product::updateOrCreate(['odoo_product_id' => $odooId], [
                    'name' => $p['name'],
                    'uom' => $p['uom'],
                    'category' => $p['category'],
                    'purchasable' => $p['purchasable'],
                    'odoo_company_ids' => $p['companies'],
                    'costs' => $p['costs'] ?: null,
                    'unit_cost' => round($fallback, 4),
                    'active' => true,
                    'synced_at' => $now,
                ]);
            }

            // Archived, no longer stocked, or deleted in Odoo.
            $gone = Product::where('active', true)->pluck('odoo_product_id')->diff(array_keys($found));
            foreach ($gone->chunk(500) as $ids) {
                Product::where('active', true)->whereIn('odoo_product_id', $ids->values())->update(['active' => false]);
            }
        });

        return count($found);
    }

    private function storable(int $company, array $fields): array
    {
        return $this->odoo->searchRead('product.product', [['is_storable', '=', true]], $fields, 0, ['allowed_company_ids' => [$company]]);
    }

    /** @return list<int> parent companies of the outlet companies that are not outlet companies themselves */
    private function parents(array $companies): array
    {
        $rows = $this->odoo->searchRead('res.company', [['id', 'in', $companies]], ['parent_id'], 0, ['allowed_company_ids' => $companies]);
        $parents = array_map(fn ($r) => is_array($r['parent_id']) ? (int) $r['parent_id'][0] : 0, $rows);

        return array_values(array_diff(array_unique(array_filter($parents)), $companies));
    }

    /** "[DG01] Tenderloin" -> "Tenderloin": staff search by name; the code is Odoo's business. */
    private static function name(string $displayName): string
    {
        return trim(preg_replace('/^\[[^\]]*\]\s*/', '', $displayName));
    }

    /** "Goods / Daging" -> "Daging". */
    private static function category(mixed $categ): ?string
    {
        if (! is_array($categ)) {
            return null;
        }
        $parts = explode(' / ', (string) $categ[1]);

        return trim(end($parts)) ?: null;
    }
}
