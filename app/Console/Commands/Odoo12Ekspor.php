<?php

namespace App\Console\Commands;

use App\Odoo\Legacy\Odoo12Datasets;
use App\Odoo\Legacy\Odoo12Reader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/** Read-only export of Odoo 12 master data to CSV, for cleanup and import into Odoo 20. */
class Odoo12Ekspor extends Command
{
    protected $signature = 'odoo12:ekspor
        {--folder= : Folder tujuan (bawaan storage/app/private/odoo12/<waktu>)}
        {--cek : Hanya cek hak baca per data, tanpa menyimpan file}
        {--data= : Hanya data ini, dipisah koma (mis. menu_kasir,daftar_harga)}';

    protected $description = 'Ambil data induk Odoo 12 (hanya-baca) ke file CSV: produk, satuan, supplier, BoM, gudang, stok';

    public function handle(): int
    {
        try {
            $odoo = new Odoo12Reader(config('odoo12'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->option('cek') ? $this->check($odoo) : $this->export($odoo);
    }

    /** All datasets, or only those named in --data. */
    private function datasets(): array
    {
        $all = Odoo12Datasets::all();
        if (! $this->option('data')) {
            return $all;
        }

        return array_intersect_key($all, array_flip(array_map('trim', explode(',', $this->option('data')))));
    }

    private function check(Odoo12Reader $odoo): int
    {
        $rows = [];
        foreach ($this->datasets() as $name => $d) {
            try {
                $rows[] = [$name, $d['model'], '✓', number_format($odoo->count($d['model'], $d['domain']), 0, ',', '.')];
            } catch (Throwable $e) {
                $rows[] = [$name, $d['model'], '✗', mb_strimwidth($e->getMessage(), 0, 90, '…').($d['group'] !== '-' ? " → coba grup {$d['group']}" : '')];
            }
        }
        $this->table(['Data', 'Model Odoo 12', 'Bisa dibaca', 'Jumlah / alasan'], $rows);

        return collect($rows)->contains(2, '✗') ? self::FAILURE : self::SUCCESS;
    }

    private function export(Odoo12Reader $odoo): int
    {
        $folder = $this->option('folder') ?: storage_path('app/private/odoo12/'.now()->format('Ymd-His'));
        File::ensureDirectoryExists($folder);

        $summary = [];
        foreach ($this->datasets() as $name => $d) {
            try {
                $types = $odoo->fieldTypes($d['model']);
                $fields = $odoo->availableFields($d['model'], $d['fields']);
                $count = $this->writeCsv("{$folder}/{$name}.csv", $odoo, $d, $fields, $types);
                $summary[] = [$name, $d['model'], (string) $count, 'OK'];
                $this->line("  {$name}: {$count} baris");
            } catch (Throwable $e) {
                $reason = mb_strimwidth($e->getMessage(), 0, 120, '…');
                $summary[] = [$name, $d['model'], '-', "Dilewati: {$reason}"];
                $this->warn("  {$name}: dilewati ({$reason})");
            }
        }

        if (! $this->option('data')) {
            $summary[] = $this->exportCostPerCompany($odoo, "{$folder}/hpp_per_perusahaan.csv");
        }

        File::put("{$folder}/RINGKASAN.md", $this->summary($summary));
        $this->info("Selesai. File ada di {$folder}");

        return self::SUCCESS;
    }

    private function writeCsv(string $path, Odoo12Reader $odoo, array $d, array $fields, array $types): int
    {
        $tmp = "{$path}.tmp";
        $fh = fopen($tmp, 'w');
        $header = null;
        $count = 0;
        $context = $d['archived'] ? ['active_test' => false] : [];

        foreach ($odoo->each($d['model'], $d['domain'], $fields, context: $context) as $row) {
            if ($header === null) {
                $header = $this->header($fields, $types, $row);
                fputcsv($fh, $header, escape: '');
            }
            fputcsv($fh, $this->flatten($row, $header, $types), escape: '');
            $count++;
        }
        if ($header === null) {
            fputcsv($fh, $this->header($fields, $types), escape: '');
        }
        fclose($fh);
        rename($tmp, $path);

        return $count;
    }

    /**
     * Product cost (standard_price) is company-dependent in Odoo 12: each outlet company has its own value.
     * force_company reads one company's value without changing the read-only user. One column per company
     * below the parent (the parent PT KOKI holds no costs).
     */
    private function exportCostPerCompany(Odoo12Reader $odoo, string $path): array
    {
        try {
            $companies = array_filter($odoo->searchRead('res.company', [], ['name', 'parent_id']), fn ($c) => $c['parent_id']);
            $names = [];
            $costs = [];
            foreach ($companies as $c) {
                foreach ($odoo->each('product.product', [], ['name', 'standard_price'], context: ['active_test' => false, 'force_company' => $c['id']]) as $row) {
                    $names[$row['id']] = $row['name'];
                    $costs[$row['id']][$c['id']] = $row['standard_price'];
                }
            }

            $fh = fopen($path, 'w');
            fputcsv($fh, ['id', 'name', ...array_column($companies, 'name')], escape: '');
            foreach ($names as $id => $name) {
                fputcsv($fh, [$id, $name, ...array_map(
                    fn ($c) => (string) (0 + ($costs[$id][$c['id']] ?? 0)),
                    $companies,
                )], escape: '');
            }
            fclose($fh);
            $this->line('  hpp_per_perusahaan: '.count($names).' produk × '.count($companies).' perusahaan');

            return ['hpp_per_perusahaan', 'product.product (force_company)', (string) count($names), 'OK'];
        } catch (Throwable $e) {
            return ['hpp_per_perusahaan', 'product.product (force_company)', '-', 'Dilewati: '.mb_strimwidth($e->getMessage(), 0, 120, '…')];
        }
    }

    /** A many2one becomes two columns: <field> (id) and <field>_nama. Types can be unknown, so an [id, name] value counts too. */
    private function header(array $fields, array $types, ?array $row = null): array
    {
        $header = ['id'];
        foreach ($fields as $f) {
            $header[] = $f;
            if (($types[$f] ?? null) === 'many2one' || is_array($row[$f] ?? null)) {
                $header[] = "{$f}_nama";
            }
        }

        return $header;
    }

    private function flatten(array $row, array $header, array $types): array
    {
        $out = [];
        foreach ($header as $col) {
            if (str_ends_with($col, '_nama') && ! array_key_exists($col, $row)) {
                $value = $row[substr($col, 0, -5)] ?? null;
                $out[] = is_array($value) ? ($value[1] ?? '') : '';

                continue;
            }
            $value = $row[$col] ?? null;
            $out[] = match (true) {
                is_array($value) => $value[0] ?? '',
                ($types[$col] ?? null) === 'boolean' => $value ? 1 : 0,
                $value === false, $value === null => '',
                is_float($value) && floor($value) == $value => (string) (int) $value,
                default => $value,
            };
        }

        return $out;
    }

    private function summary(array $rows): string
    {
        $md = "# Ekspor Odoo 12\n\n".now()->format('Y-m-d H:i').' · database `'.config('odoo12.database')."`\n\n";
        $md .= "| Data | Model | Baris | Status |\n|---|---|---|---|\n";
        foreach ($rows as $r) {
            $md .= '| '.implode(' | ', array_map(fn ($v) => str_replace('|', '/', $v), $r))." |\n";
        }

        return $md."\nRiwayat transaksi dan jurnal tidak diekspor; tetap bisa dilihat di Odoo 12.\n";
    }
}
