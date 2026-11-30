<?php

namespace App\Console\Commands;

use App\Odoo\Import\ImportProblem;
use App\Odoo\Import\MasterDataImport;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use Illuminate\Console\Command;

/**
 * Writes the cleaned Odoo 12 master data into Odoo 20 (see MasterDataImport). Without --jalankan it is a dry run
 * that checks the plan against Odoo and writes nothing. Writing needs an Odoo administrator's API key
 * (ODOO_ADMIN_API_KEY), made for the import only and revoked afterwards; it is never printed.
 */
class OdooImporDataInduk extends Command
{
    protected $signature = 'odoo:impor-data-induk
        {folder : Folder ekspor Odoo 12 yang berisi impor-odoo20/ (hasil tools/odoo12/rencana_impor.py)}
        {--jalankan : Tulis ke Odoo. Tanpa ini hanya uji kering}';

    protected $description = 'Impor data induk Odoo 12 yang sudah dibersihkan (satuan, kategori, bahan, biaya, supplier, harga) ke Odoo 20';

    public function handle(): int
    {
        if (config('odoo.driver') === 'fake') {
            $this->error('ODOO_DRIVER masih "fake": arahkan .env ke Odoo 20 (json2) sebelum mengimpor.');

            return self::FAILURE;
        }

        $write = (bool) $this->option('jalankan');
        $admin = (bool) config('odoo.admin_api_key');
        if ($write && ! $admin) {
            $this->error('Isi ODOO_ADMIN_API_KEY di .env dengan API key admin Odoo (berlaku 1 hari) untuk menulis. Cabut key itu setelah impor.');

            return self::FAILURE;
        }

        $this->line('Odoo tujuan: '.config('odoo.url').' · database '.config('odoo.database').' · '.($admin ? 'user admin' : 'user integrasi (baca saja)'));

        try {
            // The admin key only when it is there; a dry run can read with the integration user.
            $import = new MasterDataImport($admin ? app('odoo.admin') : app(OdooGateway::class), MasterDataImport::folder($this->argument('folder')));
            $this->table(['Langkah', 'Di rencana', 'Sudah ada di Odoo', 'Akan dibuat'], $import->preview());

            if (! $write) {
                $this->printWarnings($import);
                $this->info('Uji kering: tidak ada yang ditulis. Tambahkan --jalankan untuk menulis ke Odoo.');

                return self::SUCCESS;
            }

            $import->run(fn (string $message) => $this->line($message));
            $this->printWarnings($import);
            $this->info('Cek ulang:');
            foreach ($import->check() as $line) {
                $this->line("  {$line}");
            }
        } catch (ImportProblem|OdooException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Selesai. Jalankan odoo:sinkron-produk dan odoo:sinkron-supplier di server aplikasi, lalu cabut API key admin.');

        return self::SUCCESS;
    }

    private function printWarnings(MasterDataImport $import): void
    {
        foreach (array_unique($import->warnings()) as $warning) {
            $this->warn($warning);
        }
    }
}
