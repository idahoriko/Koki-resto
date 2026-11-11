<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooGateway;

trait WritesIdempotently
{
    protected function ref(Submission $submission): string
    {
        return config('odoo.ref_prefix').$submission->id;
    }

    protected function findExisting(OdooGateway $odoo, string $model, Submission $submission): ?OdooResult
    {
        $rows = $odoo->searchRead($model, [[config('odoo.ref_field'), '=', $this->ref($submission)]], ['id', 'name'], 1);

        return $rows ? new OdooResult($model, (int) $rows[0]['id'], $rows[0]['name'] ?? null) : null;
    }

    protected function readName(OdooGateway $odoo, string $model, int $id): ?string
    {
        return $odoo->call($model, 'read', [[$id]], ['fields' => ['name']])[0]['name'] ?? null;
    }
}
