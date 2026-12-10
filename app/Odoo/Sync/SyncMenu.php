<?php

namespace App\Odoo\Sync;

use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OptionGroup;
use App\Models\OptionValue;
use App\Models\Outlet;
use App\Odoo\OdooGateway;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Copies each outlet's Odoo restaurant cashier (pos.config with module_pos_restaurant) into the app: POS categories,
 * the menu priced with the cashier's pricelist and taxes, no-variant options (doneness, sauce), and the tables. Also the
 * shared list of choices (every no-variant attribute and its values), from which managers and back office pick a
 * dish's choices.
 *
 * Each outlet is read in its POS company (Odoo 12 pattern: a separate "POS ..." company for sales), so Odoo's
 * multi-company rules decide what the outlet sells. Only what an order line will need is kept; Odoo prices the bill.
 * Items and tables that disappear from Odoo are switched off, never deleted. An empty answer keeps what guests see:
 * it is far more likely a setup problem than an empty restaurant. Run inside the tenant.
 *
 * Pricelist rules: fixed price, and discount or surcharge on the sales price (with rounding, surcharge and margins),
 * on a variant, a product, a category or everything, for 1 unit and valid today. Rules based on cost or on another
 * pricelist are reported and the sales price is used. Taxes: percent taxes only.
 */
class SyncMenu
{
    private const PRODUCT_FIELDS = [
        'display_name', 'product_tmpl_id', 'lst_price', 'price_extra', 'taxes_id', 'pos_categ_ids', 'type', 'categ_id',
        'public_description', 'description_sale',
    ];

    private const RULE_FIELDS = [
        'applied_on', 'compute_price', 'base', 'fixed_price', 'price_discount', 'price_round', 'price_surcharge',
        'price_min_margin', 'price_max_margin', 'product_tmpl_id', 'product_id', 'categ_id', 'min_quantity', 'date_start', 'date_end',
    ];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private OdooGateway $odoo, private CurrentTenant $tenant) {}

    /** What the last sync of the tenant reported, for back office: {at, items, tables, warnings}. */
    public static function lastResult(int $tenantId): ?array
    {
        return Cache::get("menu-sync:{$tenantId}");
    }

    /** @return array{items: int, tables: int, warnings: list<string>} */
    public function forTenant(): array
    {
        $this->warnings = [];
        $items = $tables = 0;
        $categories = null;
        $library = false;

        foreach (Outlet::orderBy('id')->get() as $outlet) {
            $company = (int) ($outlet->odoo_pos_company_id ?: $outlet->odoo_company_id);
            if (! $company) {
                $this->warn($outlet, 'belum terhubung ke perusahaan Odoo (jalankan odoo:sinkron-outlet).');

                continue;
            }
            $context = ['allowed_company_ids' => [$company]];

            $config = $this->cashier($outlet, $company, $context);
            if (! $config) {
                $this->warn($outlet, 'belum ada kasir mode restoran di Odoo.');

                continue;
            }
            $outlet->forceFill([
                'odoo_pos_config_id' => (int) $config['id'],
                'pos_tax_included' => ($config['iface_tax_included'] ?? 'total') === 'total',
                'odoo_fiscal_position_id' => is_array($config['default_fiscal_position_id'] ?? null) ? (int) $config['default_fiscal_position_id'][0] : null,
            ])->save();

            // POS categories are shared by all companies: read them once.
            $categories ??= $this->categories($context);
            // So are product attributes, the shared list of choices.
            if (! $library) {
                $this->library($context);
                $library = true;
            }
            $items += $this->menu($outlet, $config, $categories, $context);
            $tables += $this->tables($outlet, $config, $context);
        }

        $result = ['items' => $items, 'tables' => $tables, 'warnings' => array_values(array_unique($this->warnings))];
        Cache::forever("menu-sync:{$this->tenant->id()}", ['at' => now()->toIso8601String(), ...$result]);

        return $result;
    }

    private function cashier(Outlet $outlet, int $company, array $context): ?array
    {
        $configs = $this->odoo->searchRead('pos.config', [['company_id', '=', $company], ['module_pos_restaurant', '=', true]],
            ['name', 'pricelist_id', 'iface_tax_included', 'default_fiscal_position_id', 'limit_categories', 'iface_available_categ_ids'], 0, $context);
        if (count($configs) < 2) {
            return $configs[0] ?? null;
        }

        // "POS OBONK SOLO" for outlet "Obonk Solo", not "POS OBONK SOLO (BACKDATE)".
        $key = fn (string $name) => preg_replace('/[^a-z0-9]/', '', preg_replace('/^pos\s+/', '', mb_strtolower($name)));
        usort($configs, fn ($a, $b) => $a['id'] <=> $b['id']);

        return collect($configs)->first(fn ($c) => $key($c['name']) === $key($outlet->name)) ?? $configs[0];
    }

    /** @return array<int, MenuCategory> by Odoo POS category id */
    private function categories(array $context): array
    {
        $rows = $this->odoo->searchRead('pos.category', [], ['name', 'sequence'], 0, $context);
        $known = MenuCategory::get()->keyBy('odoo_pos_category_id');
        if (! $rows) {
            return $known->all();
        }

        $byOdooId = [];
        foreach ($rows as $row) {
            $category = $known[(int) $row['id']] ?? new MenuCategory(['odoo_pos_category_id' => (int) $row['id']]);
            $category->fill(['name' => $row['name'], 'sequence' => (int) ($row['sequence'] ?? 0), 'active' => true]);
            if (! $category->station_set_by_user) {
                $category->station = MenuCategory::defaultStation($row['name']);
            }
            $category->save();
            $byOdooId[(int) $row['id']] = $category;
        }
        MenuCategory::whereNotIn('odoo_pos_category_id', array_keys($byOdooId))->update(['active' => false]);

        return $byOdooId;
    }

    /**
     * The shared list of choices: every no-variant attribute (Odoo shares them across companies) and its values, in
     * Odoo's order. Groups and values gone from Odoo are switched off; an empty answer keeps the list.
     */
    private function library(array $context): void
    {
        $attributes = $this->odoo->searchRead('product.attribute', [['create_variant', '=', 'no_variant']], ['name', 'display_type', 'sequence'], 0, $context);
        if (! $attributes) {
            return;
        }
        $values = $this->odoo->searchRead('product.attribute.value', [['attribute_id', 'in', array_map(fn ($a) => (int) $a['id'], $attributes)]],
            ['name', 'sequence', 'attribute_id'], 0, $context);

        DB::transaction(function () use ($attributes, $values) {
            $groups = OptionGroup::get()->keyBy('odoo_attribute_id');
            $byOdooId = [];
            foreach ($attributes as $row) {
                $group = $groups[(int) $row['id']] ?? new OptionGroup(['odoo_attribute_id' => (int) $row['id']]);
                $group->fill(['name' => $row['name'], 'multi' => ($row['display_type'] ?? 'radio') === 'multi',
                    'sequence' => (int) ($row['sequence'] ?? 0), 'active' => true])->save();
                $byOdooId[(int) $row['id']] = $group;
            }
            OptionGroup::whereNotIn('odoo_attribute_id', array_keys($byOdooId))->update(['active' => false]);

            $known = OptionValue::get()->keyBy('odoo_value_id');
            $seen = [];
            foreach ($values as $row) {
                $group = $byOdooId[self::id($row['attribute_id'])] ?? null;
                if (! $group) {
                    continue;
                }
                $value = $known[(int) $row['id']] ?? new OptionValue(['odoo_value_id' => (int) $row['id']]);
                $value->fill(['option_group_id' => $group->id, 'name' => $row['name'], 'sequence' => (int) ($row['sequence'] ?? 0), 'active' => true])->save();
                $seen[] = (int) $row['id'];
            }
            OptionValue::whereNotIn('odoo_value_id', $seen)->update(['active' => false]);
        });
    }

    /** @param  array<int, MenuCategory>  $categories */
    private function menu(Outlet $outlet, array $config, array $categories, array $context): int
    {
        $products = $this->odoo->searchRead('product.product', [['available_in_pos', '=', true], ['sale_ok', '=', true]], self::PRODUCT_FIELDS, 0, $context);
        if (! empty($config['limit_categories'])) {
            $allowed = array_map('intval', (array) ($config['iface_available_categ_ids'] ?? []));
            $products = array_filter($products, fn ($p) => array_intersect(array_map('intval', (array) $p['pos_categ_ids']), $allowed));
        }
        if (! $products) {
            $this->warn($outlet, 'Odoo tidak mengirim menu; menu lama dipertahankan.');

            return MenuItem::where('outlet_id', $outlet->id)->where('active', true)->count();
        }

        $menu = [];
        foreach ($products as $product) {
            $name = self::name($product['display_name']);
            if (($product['type'] ?? null) === 'combo') {
                $this->warn($outlet, "paket \"{$name}\" dilewati (paket belum didukung).");

                continue;
            }
            // Items outside any POS category are Odoo's own (service fee, tips), not dishes.
            $category = collect((array) $product['pos_categ_ids'])->map(fn ($id) => $categories[(int) $id] ?? null)->filter()->first();
            if ($category) {
                $menu[] = ['product' => $product + ['name' => $name], 'category' => $category];
            }
        }

        $rules = $this->rules($config, $context);
        $paths = $this->categoryPaths($menu, $rules);
        $taxMap = $this->taxMap($outlet, $context);
        $taxes = $this->taxes($outlet, $menu, $taxMap, $context);
        $options = $this->options($menu, $context);
        $taxIncluded = (bool) $outlet->pos_tax_included;

        $now = now();
        $kept = [];
        DB::transaction(function () use ($outlet, $menu, $rules, $paths, $taxes, $taxMap, $options, $taxIncluded, $now, &$kept) {
            foreach ($menu as $i => ['product' => $p, 'category' => $category]) {
                $template = (int) $p['product_tmpl_id'][0];
                $itemOptions = array_key_exists($template, $options) ? $options[$template] : [];
                if ($itemOptions === null) {
                    $this->warn($outlet, "\"{$p['name']}\" dilewati (pilihan varian dinamis belum didukung).");

                    continue;
                }

                $productTaxes = array_values(array_filter(array_map(fn ($id) => $taxes[(int) $id] ?? null, (array) $p['taxes_id'])));
                $itemTaxes = array_values(array_filter(array_map(fn ($id) => $taxes[$id] ?? null, self::mapTaxes((array) $p['taxes_id'], $taxMap))));
                $show = fn (float $amount) => Money::clean(self::shown($amount, $itemTaxes, $taxIncluded));
                $price = $this->price($outlet, $p, $rules, $paths);

                MenuItem::updateOrCreate(['outlet_id' => $outlet->id, 'odoo_product_id' => (int) $p['id']], [
                    'odoo_template_id' => $template,
                    'menu_category_id' => $category->id,
                    'name' => $p['name'],
                    'description' => self::description($p),
                    'price' => $price,
                    'display_price' => $show($price),
                    'taxes' => $itemTaxes,
                    'product_taxes' => $productTaxes,
                    'options' => array_map(fn ($option) => [...$option, 'values' => array_map(
                        fn ($v) => [...$v, 'display_extra' => $show($v['price_extra'])], $option['values'],
                    )], $itemOptions),
                    'sequence' => $i,
                    'active' => true,
                    'synced_at' => $now,
                ]);
                $kept[] = (int) $p['id'];
            }

            MenuItem::where('outlet_id', $outlet->id)->where('active', true)->whereNotIn('odoo_product_id', $kept)->update(['active' => false]);
        });

        return count($kept);
    }

    /** The cashier's pricelist rules in Odoo's order: variant, product, category, global; bigger minimums first. */
    private function rules(array $config, array $context): array
    {
        if (! is_array($config['pricelist_id'] ?? null)) {
            return [];
        }
        $rules = $this->odoo->searchRead('product.pricelist.item', [['pricelist_id', '=', (int) $config['pricelist_id'][0]]], self::RULE_FIELDS, 0, $context);
        $now = now('UTC')->format('Y-m-d H:i:s');
        $rules = array_filter($rules, fn ($r) => (float) ($r['min_quantity'] ?? 0) <= 1
            && (empty($r['date_start']) || $r['date_start'] <= $now)
            && (empty($r['date_end']) || $r['date_end'] >= $now));

        $order = fn ($r) => [$r['applied_on'], -(float) $r['min_quantity'], -self::id($r['categ_id']), -(int) $r['id']];
        usort($rules, fn ($a, $b) => $order($a) <=> $order($b));

        return $rules;
    }

    /** @return array<int, string> parent_path of the product categories the menu and the category rules use */
    private function categoryPaths(array $menu, array $rules): array
    {
        $categoryRules = array_filter($rules, fn ($r) => $r['applied_on'] === '2_product_category');
        if (! $categoryRules) {
            return [];
        }
        $ids = array_values(array_unique(array_filter([
            ...array_map(fn ($m) => self::id($m['product']['categ_id']), $menu),
            ...array_map(fn ($r) => self::id($r['categ_id']), $categoryRules),
        ])));

        return collect($this->odoo->searchRead('product.category', [['id', 'in', $ids]], ['parent_path']))
            ->mapWithKeys(fn ($c) => [(int) $c['id'] => (string) $c['parent_path']])->all();
    }

    private function price(Outlet $outlet, array $product, array $rules, array $paths): float
    {
        $base = (float) $product['lst_price'];
        foreach ($rules as $rule) {
            if (! self::applies($rule, $product, $paths)) {
                continue;
            }
            if ($rule['compute_price'] === 'fixed') {
                // A product-wide fixed price still adds the variant's own extra, like Odoo.
                $extra = $rule['applied_on'] === '0_product_variant' ? 0 : (float) ($product['price_extra'] ?? 0);

                return round((float) $rule['fixed_price'] + $extra, 2);
            }
            if (in_array($rule['compute_price'], ['discount', 'markup'], true) && ($rule['base'] ?? 'list_price') === 'list_price') {
                $price = $base - $base * (float) $rule['price_discount'] / 100;
                if ((float) $rule['price_round']) {
                    $price = round($price / (float) $rule['price_round']) * (float) $rule['price_round'];
                }
                $price += (float) $rule['price_surcharge'];
                if ((float) $rule['price_min_margin']) {
                    $price = max($price, $base + (float) $rule['price_min_margin']);
                }
                if ((float) $rule['price_max_margin']) {
                    $price = min($price, $base + (float) $rule['price_max_margin']);
                }

                return round($price, 2);
            }

            $this->warn($outlet, "harga \"{$product['name']}\" memakai aturan daftar harga yang belum didukung; dipakai harga jual Rp".number_format($base, 0, ',', '.').'.');

            return $base;
        }

        return $base;
    }

    private static function applies(array $rule, array $product, array $paths): bool
    {
        return match ($rule['applied_on']) {
            '0_product_variant' => self::id($rule['product_id']) === (int) $product['id'],
            '1_product' => self::id($rule['product_tmpl_id']) === self::id($product['product_tmpl_id']),
            '2_product_category' => isset($paths[self::id($product['categ_id'])], $paths[self::id($rule['categ_id'])])
                && str_starts_with($paths[self::id($product['categ_id'])], $paths[self::id($rule['categ_id'])]),
            default => true,
        };
    }

    /** @return array<int, array{id: int, name: string, amount: int|float, included: bool}> percent taxes by id */
    private function taxes(Outlet $outlet, array $menu, ?array $taxMap, array $context): array
    {
        $ids = array_merge([], ...array_map(fn ($m) => array_map('intval', (array) $m['product']['taxes_id']), $menu));
        $ids = array_values(array_unique([...$ids, ...self::mapTaxes($ids, $taxMap)]));
        if (! $ids) {
            return [];
        }

        $taxes = [];
        foreach ($this->odoo->searchRead('account.tax', [['id', 'in', $ids]], ['name', 'amount', 'amount_type', 'price_include'], 0, $context) as $tax) {
            if ($tax['amount_type'] !== 'percent') {
                $this->warn($outlet, "pajak \"{$tax['name']}\" bukan persen; tidak dihitung di harga yang tampil.");

                continue;
            }
            $taxes[(int) $tax['id']] = ['id' => (int) $tax['id'], 'name' => $tax['name'], 'amount' => Money::clean($tax['amount']), 'included' => (bool) $tax['price_include']];
        }

        return $taxes;
    }

    /**
     * The cashier's default fiscal position as Odoo 20 keeps it: tax_map = {original tax id: [replacing tax ids]}, an
     * empty list dropping the tax. Null without a fiscal position.
     *
     * @return array<int, int[]>|null
     */
    private function taxMap(Outlet $outlet, array $context): ?array
    {
        if (! $outlet->odoo_fiscal_position_id) {
            return null;
        }
        $position = $this->odoo->searchRead('account.fiscal.position', [['id', '=', $outlet->odoo_fiscal_position_id]], ['name', 'tax_map'], 1, $context)[0] ?? null;
        if (! $position) {
            $this->warn($outlet, 'posisi fiskal kasir tidak terbaca; pajak produk dipakai.');

            return null;
        }
        $map = [];
        foreach ((array) ($position['tax_map'] ?: []) as $original => $replacing) {
            $map[(int) $original] = array_map('intval', (array) $replacing);
        }

        return $map;
    }

    /** @return int[] the taxes the cashier puts on a line for a product with these taxes */
    public static function mapTaxes(array $ids, ?array $taxMap): array
    {
        $ids = array_map('intval', $ids);
        if ($taxMap === null) {
            return $ids;
        }

        return array_values(array_unique(array_merge([], ...array_map(fn ($id) => $taxMap[$id] ?? [$id], $ids))));
    }

    /** The price as the cashier shows it: with tax ('total') or without ('subtotal'). */
    public static function shown(float $amount, array $taxes, bool $taxIncluded): float
    {
        $rate = fn (bool $included) => array_sum(array_map(fn ($t) => $t['included'] === $included ? $t['amount'] / 100 : 0, $taxes));

        return $taxIncluded ? $amount * (1 + $rate(false)) : $amount / (1 + $rate(true));
    }

    /** The price before tax (as the pricelist keeps it) behind a price shown on the menu: shown()'s inverse. */
    public static function beforeTax(float $shown, array $taxes, bool $taxIncluded): float
    {
        $rate = fn (bool $included) => array_sum(array_map(fn ($t) => $t['included'] === $included ? $t['amount'] / 100 : 0, $taxes));

        return $taxIncluded ? $shown / (1 + $rate(false)) : $shown * (1 + $rate(true));
    }

    /**
     * No-variant options per product template. null marks a template with dynamic variants, which the app skips.
     *
     * @return array<int, list<array>|null>
     */
    private function options(array $menu, array $context): array
    {
        $templates = array_values(array_unique(array_map(fn ($m) => (int) $m['product']['product_tmpl_id'][0], $menu)));
        $lines = $this->odoo->searchRead('product.template.attribute.line', [['product_tmpl_id', 'in', $templates]],
            ['product_tmpl_id', 'attribute_id', 'product_template_value_ids', 'sequence'], 0, $context);
        if (! $lines) {
            return [];
        }

        $attributes = collect($this->odoo->searchRead('product.attribute', [['id', 'in', array_values(array_unique(array_map(fn ($l) => self::id($l['attribute_id']), $lines)))]],
            ['name', 'display_type', 'create_variant'], 0, $context))->keyBy('id');
        $values = collect($this->odoo->searchRead('product.template.attribute.value', [['id', 'in', array_merge(...array_map(fn ($l) => array_map('intval', (array) $l['product_template_value_ids']), $lines))]],
            ['name', 'price_extra', 'ptav_active', 'attribute_line_id', 'sequence', 'product_attribute_value_id'], 0, $context))
            ->filter(fn ($v) => $v['ptav_active'] ?? true)
            ->sortBy([['sequence', 'asc'], ['id', 'asc']])
            ->groupBy(fn ($v) => self::id($v['attribute_line_id']));

        $options = [];
        foreach (collect($lines)->sortBy([['sequence', 'asc'], ['id', 'asc']]) as $line) {
            $template = self::id($line['product_tmpl_id']);
            $attribute = $attributes[self::id($line['attribute_id'])] ?? null;
            if (! $attribute || (array_key_exists($template, $options) && $options[$template] === null)) {
                continue;
            }
            if ($attribute['create_variant'] === 'dynamic') {
                $options[$template] = null;

                continue;
            }
            // Variant attributes ('always') are separate Odoo products already; only no-variant ones are options.
            if ($attribute['create_variant'] !== 'no_variant') {
                continue;
            }
            $options[$template][] = [
                'attribute_id' => (int) $attribute['id'],
                'name' => $attribute['name'],
                'display_type' => $attribute['display_type'],
                'values' => ($values[(int) $line['id']] ?? new Collection)->map(fn ($v) => [
                    'id' => (int) $v['id'], 'attribute_value_id' => self::id($v['product_attribute_value_id'] ?? 0) ?: null,
                    'name' => $v['name'], 'price_extra' => Money::clean($v['price_extra']),
                ])->values()->all(),
            ];
        }

        return $options;
    }

    private function tables(Outlet $outlet, array $config, array $context): int
    {
        $floors = collect($this->odoo->searchRead('restaurant.floor', [['pos_config_ids', 'in', [(int) $config['id']]], ['active', '=', true]], ['name', 'sequence'], 0, $context))
            ->keyBy('id');
        $rows = $floors->isEmpty() ? [] : $this->odoo->searchRead('restaurant.table', [['floor_id', 'in', $floors->keys()->all()], ['active', '=', true]],
            ['floor_id', 'table_number', 'seats'], 0, $context);
        if (! $rows) {
            $this->warn($outlet, 'Odoo tidak mengirim meja; meja lama dipertahankan.');

            return DiningTable::where('outlet_id', $outlet->id)->where('active', true)->count();
        }

        $now = now();
        $known = DiningTable::seated()->where('outlet_id', $outlet->id)->get()->keyBy('odoo_table_id');
        DB::transaction(function () use ($outlet, $floors, $rows, $known, $now) {
            foreach ($rows as $row) {
                $floor = $floors[self::id($row['floor_id'])];
                $table = $known[(int) $row['id']] ?? new DiningTable([
                    'outlet_id' => $outlet->id, 'odoo_table_id' => (int) $row['id'], 'qr_code' => DiningTable::newQrCode(),
                ]);
                $table->fill([
                    'odoo_floor_id' => (int) $floor['id'], 'floor_name' => $floor['name'], 'number' => (int) $row['table_number'],
                    'seats' => (int) ($row['seats'] ?? 1), 'active' => true, 'synced_at' => $now,
                ])->save();
            }
            DiningTable::seated()->where('outlet_id', $outlet->id)->where('active', true)
                ->whereNotIn('odoo_table_id', array_map(fn ($r) => (int) $r['id'], $rows))->update(['active' => false]);
        });

        return count($rows);
    }

    private function warn(Outlet $outlet, string $message): void
    {
        $this->warnings[] = "{$outlet->name}: {$message}";
    }

    /** Id of a many2one value ([id, name] or false). */
    private static function id(mixed $value): int
    {
        return is_array($value) ? (int) ($value[0] ?? 0) : (int) $value;
    }

    /** "[KS] Kopi Susu" -> "Kopi Susu": guests read the name; the code is Odoo's business. */
    /**
     * What guests read under the dish: Odoo's public description (the one its own self-order shows, HTML), or the
     * sales description. Plain text, at most 500 characters.
     */
    private static function description(array $product): ?string
    {
        foreach (['public_description', 'description_sale'] as $field) {
            $html = (string) ($product[$field] ?? '');
            $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>#i', ' ', $html)), ENT_QUOTES | ENT_HTML5)));
            if ($text !== '') {
                return Str::limit($text, 500);
            }
        }

        return null;
    }

    private static function name(string $displayName): string
    {
        return trim(preg_replace('/^\[[^\]]*\]\s*/', '', $displayName));
    }
}
