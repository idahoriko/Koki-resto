<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use Illuminate\Support\Facades\Storage;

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

    /**
     * Attaches the photo stored for the submission (payload photo_path) to an Odoo record, once: a retry finds the
     * attachment by its name, which carries the submission reference. A photo missing from the server stops the
     * write, so nothing reaches Odoo without the evidence staff took.
     */
    protected function attachPhoto(OdooGateway $odoo, Submission $submission, string $model, int $resId, string $label, ?string $description, array $context): void
    {
        $path = $submission->payload['photo_path'] ?? null;
        if (! $path) {
            return;
        }

        $disk = Storage::disk(config('staff.photo_disk'));
        if (! $disk->exists($path)) {
            throw new OdooException("Foto {$label} untuk {$this->ref($submission)} tidak ditemukan di server.");
        }

        $name = ucfirst($label).' '.$this->ref($submission).'.'.pathinfo($path, PATHINFO_EXTENSION);
        $exists = $odoo->searchRead('ir.attachment', [
            ['res_model', '=', $model], ['res_id', '=', $resId], ['name', '=', $name],
        ], ['id'], 1, $context);

        if (! $exists) {
            $odoo->create('ir.attachment', array_filter([
                'name' => $name,
                'type' => 'binary',
                // Odoo 20 dropped ir.attachment.datas; "raw" takes the content, base64-encoded over JSON.
                'raw' => base64_encode($disk->get($path)),
                'mimetype' => $disk->mimeType($path) ?: 'image/jpeg',
                'res_model' => $model,
                'res_id' => $resId,
                'description' => $description,
            ], fn ($v) => $v !== null), $context);
        }
    }

    protected function readName(OdooGateway $odoo, string $model, int $id, array $context = []): ?string
    {
        return $odoo->call($model, 'read', [$id], array_filter(['fields' => ['name'], 'context' => $context]))[0]['name'] ?? null;
    }
}
