<?php

namespace App\Odoo\Import;

use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Support\Quantity;
use Illuminate\Support\Str;
use SplFileObject;

/**
 * Odoo 12 master data, cleaned by tools/odoo12/rencana_impor.py, written into Odoo 20: units, categories, stocked
 * ingredients, their cost per company, suppliers, and supplier prices.
 *
 * Writes with Odoo's own import method (load), the one behind Odoo's Import menu. Every row carries an external id
 * (__import__.koki12_<kind>_<key>), so running the import again updates the same records instead of duplicating
 * them, and each batch goes in whole or not at all. An existing product keeps its unit: Odoo refuses a unit change
 * once stock has moved.
 *
 * Odoo 12 costs and supplier prices are per Odoo 12 unit, nearly always PCS ("PACK 160 gr"). The plan gives each
 * product its new stock unit and how many of it one Odoo 12 unit holds (factor), so cost per kg = cost per PCS ÷
 * factor, price likewise, and minimum quantity × factor. Costs are company-dependent in Odoo (standard_price), so
 * they are loaded one company at a time with that company in allowed_company_ids.
 *
 * Everything that must match Odoo 20 (companies by name, units) is checked before anything is written.
 */
class MasterDataImport
{
    public const MODULE = '__import__';

    private const PREFIX = 'koki12_';

    private const BATCH = 200;

    /** @var list<array<string, string>> */
    private array $units;

    /** @var array<string, array<string, string>> by key */
    private array $categories;

    /** @var array<string, array<string, string>> by Odoo 12 id */
    private array $products;

    /** @var list<array<string, string>> */
    private array $costs;

    /** @var array<string, array<string, string>> by key */
    private array $suppliers;

    /** @var list<array<string, string>> */
    private array $prices;

    /** @var array<string, int> upper-case name => Odoo 20 id */
    private array $companies = [];

    /** @var array<string, int> lower-case name => Odoo 20 id */
    private array $uoms = [];

    /** @var array<string, array{model: string, res_id: int}> external id name (without module) => record */
    private array $existing = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private OdooGateway $odoo, string $dir)
    {
        $this->units = self::rows("{$dir}/satuan.csv");
        $this->categories = collect(self::rows("{$dir}/kategori.csv"))->keyBy('key')->all();
        $this->products = collect(self::rows("{$dir}/produk.csv"))->keyBy('odoo12_id')->all();
        $this->costs = self::rows("{$dir}/hpp.csv");
        $this->suppliers = collect(self::rows("{$dir}/supplier.csv"))->keyBy('key')->all();
        $this->prices = self::rows("{$dir}/harga_supplier.csv");
    }

    /** The folder with the plan: the export folder itself or its impor-odoo20/ subfolder. */
    public static function folder(string $path): string
    {
        $path = rtrim($path, '/');
        $dir = is_dir("{$path}/impor-odoo20") ? "{$path}/impor-odoo20" : $path;
        if (! is_file("{$dir}/produk.csv")) {
            throw new ImportProblem("Rencana impor tidak ditemukan di {$path}. Jalankan dulu: python3 tools/odoo12/rencana_impor.py {$path}");
        }

        return $dir;
    }

    /**
     * Checks the plan against Odoo 20 and says per step how much is planned, already there, and still to create.
     * Writes nothing.
     *
     * @return list<array{0: string, 1: int, 2: int, 3: int}>
     */
    public function preview(): array
    {
        $this->resolve(dryRun: true);

        $count = fn (string $kind, array $keys) => count(array_filter($keys, fn ($k) => isset($this->existing[self::PREFIX."{$kind}_{$k}"])));
        $newUnits = $this->missingUnits();
        $costRows = $this->costRows();

        return [
            ['Satuan', count($this->units), count($this->units) - count($newUnits), count($newUnits)],
            ['Kategori', count($this->categories), $n = $count('kategori', array_keys($this->categories)), count($this->categories) - $n],
            ['Bahan', count($this->products), $n = $count('produk', array_keys($this->products)), count($this->products) - $n],
            ['Biaya per perusahaan', count($costRows), 0, count($costRows)],
            ['Supplier', count($this->suppliers), $n = $count('supplier', array_keys($this->suppliers)), count($this->suppliers) - $n],
            ['Harga supplier', count($this->prices), $n = $count('harga', array_column($this->prices, 'odoo12_id')), count($this->prices) - $n],
        ];
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** Writes every step in order. @param callable(string): void $say */
    public function run(callable $say): void
    {
        $this->resolve();

        if ($new = $this->missingUnits()) {
            $this->load('uom.uom', ['id', 'name', 'relative_factor'],
                array_map(fn ($u) => [$this->xmlId('satuan', Str::slug($u['name'])), $u['name'], '1'], $new));
            $this->readUnits();
        }
        $say('Satuan siap.');

        // A category's parent must exist before the batch that refers to it.
        $loaded = [];
        while (count($loaded) < count($this->categories)) {
            $level = array_filter($this->categories, fn ($c, $k) => ! isset($loaded[$k])
                && ($c['parent_key'] === '' || isset($loaded[$c['parent_key']])), ARRAY_FILTER_USE_BOTH);
            if (! $level) {
                throw new ImportProblem('Kategori induk tidak ditemukan: '.implode(', ', array_diff(array_keys($this->categories), array_keys($loaded))));
            }
            $this->load('product.category', ['id', 'name', 'parent_id/id'], array_map(fn ($c) => [
                $this->xmlId('kategori', $c['key']), $c['name'], $c['parent_key'] === '' ? '' : $this->xmlId('kategori', $c['parent_key']),
            ], array_values($level)));
            $loaded += array_fill_keys(array_keys($level), true);
        }
        $say(count($this->categories).' kategori siap.');

        $new = array_filter($this->products, fn ($p) => ! isset($this->existing[self::PREFIX."produk_{$p['odoo12_id']}"]));
        $old = array_diff_key($this->products, $new);
        $this->load('product.template', ['id', 'name', 'type', 'is_storable', 'purchase_ok', 'sale_ok', 'categ_id/id', 'uom_id/.id'],
            array_map(fn ($p) => [
                $this->xmlId('produk', $p['odoo12_id']), $p['name'], 'consu', '1', '1', '0',
                $this->xmlId('kategori', $p['category_key']), (string) $this->uoms[mb_strtolower($p['uom'])],
            ], array_values($new)));
        // Name and category only: the unit stays as it is once the product exists.
        $this->load('product.template', ['id', 'name', 'categ_id/id'], array_map(fn ($p) => [
            $this->xmlId('produk', $p['odoo12_id']), $p['name'], $this->xmlId('kategori', $p['category_key']),
        ], array_values($old)));
        $say(count($new).' bahan dibuat, '.count($old).' diperbarui.');

        $byCompany = collect($this->costRows())->groupBy('company_id')->sortKeys();
        foreach ($byCompany as $companyId => $rows) {
            $this->load('product.template', ['id', 'standard_price'],
                $rows->map(fn ($r) => [$this->xmlId('produk', $r['odoo12_id']), self::number($r['cost'])])->all(),
                ['allowed_company_ids' => [(int) $companyId]]);
        }
        $say('Biaya ditulis untuk '.$byCompany->count().' perusahaan.');

        $this->load('res.partner', ['id', 'name', 'is_company', 'supplier_rank', 'phone', 'city', 'company_id/.id'],
            array_map(fn ($s) => [
                $this->xmlId('supplier', $s['key']), $s['name'], '1', '1', $s['phone'], $s['city'], $this->companyId($s['company']),
            ], array_values($this->suppliers)));
        $say(count($this->suppliers).' supplier siap.');

        $this->load('product.supplierinfo', ['id', 'partner_id/id', 'product_tmpl_id/id', 'price', 'min_qty', 'delay', 'company_id/.id'],
            array_map(function ($h) {
                $factor = $this->factor($this->products[$h['product_odoo12_id']]);

                return [
                    $this->xmlId('harga', $h['odoo12_id']),
                    $this->xmlId('supplier', $h['supplier_key']),
                    $this->xmlId('produk', $h['product_odoo12_id']),
                    self::number(round((float) $h['price'] / $factor, 2)),
                    self::number(Quantity::clean((float) $h['min_qty'] * $factor)),
                    (string) (int) $h['delay'],
                    $this->companyId($h['company']),
                ];
            }, $this->prices));
        $say(count($this->prices).' harga supplier siap.');
    }

    /**
     * Reads back what is in Odoo: external ids per model against the plan, and the cost of a few products in the
     * company with the most costs.
     *
     * @return list<string>
     */
    public function check(): array
    {
        $this->readExisting();
        $this->readUnits();
        $lines = ['uom.uom: '.(count($this->units) - count($this->missingUnits())).' dari '.count($this->units).' satuan rencana ada di Odoo'];
        foreach ([
            'product.category' => ['kategori', count($this->categories)],
            'product.template' => ['produk', count($this->products)],
            'res.partner' => ['supplier', count($this->suppliers)],
            'product.supplierinfo' => ['harga', count($this->prices)],
        ] as $model => [$kind, $planned]) {
            $found = count(array_filter($this->existing, fn ($r, $name) => $r['model'] === $model && str_starts_with($name, self::PREFIX."{$kind}_"), ARRAY_FILTER_USE_BOTH));
            $lines[] = "{$model}: {$found} dari {$planned}".($found < $planned ? '  ← KURANG' : '');
        }

        $sample = collect($this->costRows())->groupBy('company_id')->sortByDesc(fn ($rows) => $rows->count())->first();
        if ($sample) {
            $company = (int) $sample->first()['company_id'];
            foreach ($sample->take(5) as $r) {
                $tmplId = $this->existing[self::PREFIX."produk_{$r['odoo12_id']}"]['res_id'] ?? null;
                $row = $tmplId ? ($this->odoo->searchRead('product.template', [['id', '=', $tmplId]], ['standard_price'], 1, ['allowed_company_ids' => [$company]])[0] ?? null) : null;
                $actual = (float) ($row['standard_price'] ?? 0);
                $lines[] = sprintf('Biaya %s (%s): %s per %s%s', $this->products[$r['odoo12_id']]['name'], array_search($company, $this->companies, true),
                    self::number($actual), $this->products[$r['odoo12_id']]['uom'], abs($actual - $r['cost']) > 0.01 ? '  ← seharusnya '.self::number($r['cost']) : '');
            }
        }

        return $lines;
    }

    /** Reads what Odoo 20 has and checks every name, unit, and reference in the plan before anything is written. */
    private function resolve(bool $dryRun = false): void
    {
        foreach ($this->odoo->searchRead('res.company', [], ['name', 'currency_id']) as $c) {
            $this->companies[self::companyKey($c['name'])] = (int) $c['id'];
            $currency = is_array($c['currency_id'] ?? null) ? $c['currency_id'][1] : null;
            if ($currency && $currency !== 'IDR') {
                $this->warnings[] = "Mata uang perusahaan {$c['name']} di Odoo 20 adalah {$currency}, bukan IDR: periksa sebelum memakai harga.";
            }
        }
        $this->readUnits();
        $this->readExisting($dryRun);

        $problems = [];
        $named = array_merge(
            array_column($this->costRows(false), 'company'),
            array_column($this->suppliers, 'company'),
            array_column($this->prices, 'company'),
        );
        foreach (array_unique(array_filter($named)) as $name) {
            if (! isset($this->companies[self::companyKey($name)])) {
                $problems[] = "Perusahaan \"{$name}\" belum ada di Odoo 20.";
            }
        }
        $planned = array_map(fn ($u) => mb_strtolower($u['name']), $this->units);
        foreach (array_unique(array_column($this->products, 'uom')) as $uom) {
            if (! isset($this->uoms[mb_strtolower($uom)]) && ! in_array(mb_strtolower($uom), $planned, true)) {
                $problems[] = "Satuan \"{$uom}\" tidak ada di Odoo 20 dan tidak ada di satuan.csv.";
            }
        }
        foreach ($this->products as $p) {
            if (! isset($this->categories[$p['category_key']])) {
                $problems[] = "Bahan {$p['odoo12_id']} memakai kategori \"{$p['category_key']}\" yang tidak ada di kategori.csv.";
            }
            if (! is_numeric($p['factor']) || (float) $p['factor'] <= 0) {
                $problems[] = "Bahan {$p['odoo12_id']} punya isi per satuan yang tidak sah: \"{$p['factor']}\".";
            }
        }
        foreach ($this->prices as $h) {
            if (! isset($this->suppliers[$h['supplier_key']], $this->products[$h['product_odoo12_id']])) {
                $problems[] = "Harga {$h['odoo12_id']} menunjuk supplier atau bahan yang tidak diimpor.";
            }
        }
        foreach ([...array_keys($this->categories), ...array_keys($this->suppliers)] as $key) {
            if (! preg_match('/^[a-z0-9_-]+$/', (string) $key)) {
                $problems[] = "Kunci \"{$key}\" hanya boleh huruf kecil, angka, - dan _.";
            }
        }

        if ($problems) {
            throw new ImportProblem("Rencana belum cocok dengan Odoo 20, tidak ada yang ditulis:\n- ".implode("\n- ", array_slice(array_unique($problems), 0, 20)));
        }
    }

    private function readUnits(): void
    {
        $this->uoms = [];
        foreach ($this->odoo->searchRead('uom.uom', [], ['name']) as $u) {
            $this->uoms[mb_strtolower($u['name'])] ??= (int) $u['id'];
        }
    }

    /**
     * External ids this import made earlier. Only an administrator may read them; a dry run with the integration user
     * goes on without them and says so.
     */
    private function readExisting(bool $tolerant = false): void
    {
        $this->existing = [];
        try {
            $rows = $this->odoo->searchRead('ir.model.data', [['module', '=', self::MODULE], ['name', 'ilike', self::PREFIX]], ['name', 'model', 'res_id']);
        } catch (OdooException $e) {
            if (! $tolerant || ! str_contains($e->getMessage(), ' 403 ')) {
                throw $e;
            }
            $this->warnings[] = 'User integrasi tidak boleh membaca external ID, jadi kolom "Sudah ada" dianggap 0. Dengan ODOO_ADMIN_API_KEY angkanya tepat.';
            $rows = [];
        }
        foreach ($rows as $d) {
            $this->existing[$d['name']] = ['model' => $d['model'], 'res_id' => (int) $d['res_id']];
        }
    }

    /** @return list<array<string, string>> units in satuan.csv that Odoo 20 does not have yet (by name) */
    private function missingUnits(): array
    {
        return array_values(array_filter($this->units, fn ($u) => ! isset($this->uoms[mb_strtolower($u['name'])])));
    }

    /**
     * Costs above zero converted to the new unit, with the Odoo 20 company; without $resolved only the raw rows above
     * zero (to check company names before they are known).
     *
     * @return list<array{odoo12_id: string, company: string, company_id?: int, cost: float}>
     */
    private function costRows(bool $resolved = true): array
    {
        $rows = [];
        foreach ($this->costs as $c) {
            if ((float) $c['cost'] <= 0 || ! isset($this->products[$c['odoo12_id']])) {
                continue;
            }
            $row = ['odoo12_id' => $c['odoo12_id'], 'company' => $c['company'],
                'cost' => round((float) $c['cost'] / $this->factor($this->products[$c['odoo12_id']]), 2)];
            if ($resolved) {
                $row['company_id'] = $this->companies[self::companyKey($c['company'])];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Runs Odoo's load in batches and stops on the first error Odoo reports. */
    private function load(string $model, array $fields, array $rows, array $context = []): void
    {
        foreach (array_chunk($rows, self::BATCH) as $batch) {
            $result = $this->odoo->call($model, 'load', [], array_filter(['fields' => $fields, 'data' => $batch, 'context' => $context]));
            $errors = array_filter($result['messages'] ?? [], fn ($m) => ($m['type'] ?? '') === 'error');
            if (! ($result['ids'] ?? false) || $errors) {
                $messages = array_map(fn ($m) => ($m['message'] ?? '?').(isset($m['record']) ? " (baris {$m['record']})" : ''), $errors ?: ($result['messages'] ?? []));
                throw new ImportProblem("Odoo menolak {$model}: ".implode('; ', array_slice($messages, 0, 5)));
            }
            foreach (array_filter($result['messages'] ?? [], fn ($m) => ($m['type'] ?? '') === 'warning') as $m) {
                $this->warnings[] = "{$model}: {$m['message']}";
            }
        }
    }

    private function factor(array $product): float
    {
        return (float) $product['factor'] > 0 ? (float) $product['factor'] : 1.0;
    }

    private function companyId(string $name): string
    {
        return $name === '' ? '' : (string) $this->companies[self::companyKey($name)];
    }

    private function xmlId(string $kind, string $key): string
    {
        return self::MODULE.'.'.$this->xmlName($kind, $key);
    }

    private function xmlName(string $kind, string $key): string
    {
        return self::PREFIX."{$kind}_{$key}";
    }

    /** "PT KOKI" and "PT Koki" are the same company. */
    private static function companyKey(string $name): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $name)));
    }

    /** 38000, 2.5, 0.68: a plain decimal string, as Odoo's import reads it. */
    private static function number(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }

    /** @return list<array<string, string>> */
    private static function rows(string $file): array
    {
        if (! is_file($file)) {
            throw new ImportProblem("File rencana tidak ada: {$file}");
        }
        $csv = new SplFileObject($file);
        $csv->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $header = null;
        $rows = [];
        foreach ($csv as $line) {
            if ($line === [null] || $line === false) {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($h) => trim((string) $h, "\u{FEFF} "), $line);

                continue;
            }
            $rows[] = array_combine($header, array_map(fn ($v) => trim((string) $v), array_pad($line, count($header), '')));
        }

        return $rows;
    }
}
