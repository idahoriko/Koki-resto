<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

trait WritesIdempotently
{
    protected function ref(Submission $submission): string
    {
        return config('odoo.ref_prefix').$submission->id;
    }

    /**
     * Odoo 20 runs one company per outlet: every call for a submission names that company,
     * so documents land in the right company and record rules see the outlet's data.
     */
    protected function companyContext(Submission $submission): array
    {
        $outlet = $submission->outlet;

        if (! $outlet->odoo_company_id) {
            throw new OdooException("Outlet {$outlet->name} belum dihubungkan ke perusahaan Odoo. Jalankan php artisan odoo:sinkron-outlet.");
        }

        return ['allowed_company_ids' => [$outlet->odoo_company_id]];
    }

    protected function findExisting(OdooGateway $odoo, string $model, Submission $submission, array $context = []): ?OdooResult
    {
        $rows = $odoo->searchRead($model, [[config('odoo.ref_field'), '=', $this->ref($submission)]], ['id', 'name'], 1, $context);

        return $rows ? new OdooResult($model, (int) $rows[0]['id'], $rows[0]['name'] ?? null) : null;
    }

    protected function readName(OdooGateway $odoo, string $model, int $id, array $context = []): ?string
    {
        return $odoo->call($model, 'read', [$id], array_filter(['fields' => ['name'], 'context' => $context]))[0]['name'] ?? null;
    }
}
