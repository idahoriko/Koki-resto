<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;
use App\Staff\SubmissionSummary;
use Illuminate\Support\Facades\Storage;

/**
 * Terima barang -> validates the existing Odoo receipt (incoming stock.picking of a confirmed PO).
 *
 * Unlike the other writers this one creates no document: the receipt already exists. Idempotency comes
 * from a marker (APP:<submission id>) written into the receipt's Notes before validating; "origin" holds
 * the PO number there and must stay untouched. Steps, each its own JSON-2 transaction and safe to repeat:
 * attach the delivery note photo, write the note, set the counted quantity per move, then button_validate
 * with skip_backorder so Odoo moves whatever did not arrive into a backorder (as its "Create Backorder"
 * button does). A retry that finds the receipt done with our marker returns it.
 *
 * Payload: odoo_picking_id, lines[{move_id, product, uom, ordered, received, difference}], photo_path, note.
 */
class ReceiptWriter implements SubmissionWriter
{
    use WritesIdempotently;

    private const MODEL = 'stock.picking';

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $ctx = $this->companyContext($submission);
        $pickingId = (int) $p['odoo_picking_id'];
        $marker = $this->ref($submission);

        $picking = $odoo->call(self::MODEL, 'read', [$pickingId], ['fields' => ['name', 'state', 'note'], 'context' => $ctx])[0] ?? null;
        if (! $picking) {
            throw new OdooException("Penerimaan {$p['picking_name']} tidak ditemukan di Odoo.");
        }

        $note = is_string($picking['note'] ?? null) ? $picking['note'] : '';
        $ours = str_contains($note, $marker);

        if ($picking['state'] === 'done') {
            if ($ours) {
                return new OdooResult(self::MODEL, $pickingId, $picking['name']);
            }
            throw new OdooException("Penerimaan {$picking['name']} sudah divalidasi langsung di Odoo, bukan lewat aplikasi. Cek dengan purchasing sebelum dicatat ulang.");
        }
        if ($picking['state'] === 'cancel') {
            throw new OdooException("Penerimaan {$picking['name']} sudah dibatalkan di Odoo.");
        }

        $openMoves = array_column($odoo->searchRead('stock.move', [
            ['picking_id', '=', $pickingId],
            ['state', 'not in', ['done', 'cancel']],
        ], ['id'], 0, $ctx), 'id');
        $missing = array_diff(array_column($p['lines'], 'move_id'), $openMoves);
        if ($missing) {
            throw new OdooException("Isi penerimaan {$picking['name']} berubah di Odoo sejak dicatat (baris ".implode(', ', $missing).'). Cek dengan purchasing.');
        }

        $this->attachPhoto($odoo, $submission, $pickingId, $ctx);

        if (! $ours) {
            $odoo->call(self::MODEL, 'write', [$pickingId], ['vals' => ['note' => $note.$this->auditNote($submission)], 'context' => $ctx]);
        }

        foreach ($p['lines'] as $line) {
            $received = (float) $line['received'];
            // A move that is not picked goes to the backorder as a whole.
            $odoo->call('stock.move', 'write', [(int) $line['move_id']], [
                'vals' => ['quantity' => $received, 'picked' => $received > 0],
                'context' => $ctx,
            ]);
        }

        $answer = $odoo->call(self::MODEL, 'button_validate', [$pickingId], ['context' => [...$ctx, 'skip_backorder' => true]]);
        if (is_array($answer) && isset($answer['type'])) {
            throw new OdooException("Odoo meminta konfirmasi tambahan ({$answer['res_model']}) untuk {$picking['name']}. Selesaikan di Odoo lalu kirim ulang.");
        }

        $state = $odoo->call(self::MODEL, 'read', [$pickingId], ['fields' => ['state'], 'context' => $ctx])[0]['state'] ?? null;
        if ($state !== 'done') {
            throw new OdooException("Penerimaan {$picking['name']} belum selesai di Odoo (status {$state}).");
        }

        return new OdooResult(self::MODEL, $pickingId, $picking['name']);
    }

    private function attachPhoto(OdooGateway $odoo, Submission $submission, int $pickingId, array $ctx): void
    {
        $path = $submission->payload['photo_path'] ?? null;
        if (! $path) {
            return;
        }

        $disk = Storage::disk(config('staff.photo_disk'));
        if (! $disk->exists($path)) {
            throw new OdooException("Foto surat jalan untuk {$submission->payload['picking_name']} tidak ditemukan di server.");
        }

        $name = 'Surat jalan '.$this->ref($submission).'.'.pathinfo($path, PATHINFO_EXTENSION);
        $exists = $odoo->searchRead('ir.attachment', [
            ['res_model', '=', self::MODEL], ['res_id', '=', $pickingId], ['name', '=', $name],
        ], ['id'], 1, $ctx);

        if (! $exists) {
            $odoo->create('ir.attachment', [
                'name' => $name,
                'type' => 'binary',
                // Odoo 20 dropped ir.attachment.datas; "raw" takes the content, base64-encoded over JSON.
                'raw' => base64_encode($disk->get($path)),
                'mimetype' => $disk->mimeType($path) ?: 'image/jpeg',
                'res_model' => self::MODEL,
                'res_id' => $pickingId,
            ], $ctx);
        }
    }

    /** Who received what, for purchasing reading the receipt in Odoo. */
    private function auditNote(Submission $submission): string
    {
        $p = $submission->payload;
        $e = fn (?string $v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $who = $submission->staffMember?->name ?? 'staf';
        $at = $submission->created_at->timezone(config('app.display_timezone'))->format('d/m/Y H.i');

        $html = "<p><b>{$e($this->ref($submission))}</b> Diterima lewat aplikasi KOKI oleh {$e($who)}, {$at} WIB.</p>";

        $diffs = array_filter($p['lines'], fn ($l) => $l['difference'] != 0);
        if ($diffs) {
            $html .= '<p>Selisih dari pesanan:</p><ul>'.implode('', array_map(fn ($l) => sprintf(
                '<li>%s: dipesan %s %s, diterima %s %s</li>',
                $e($l['product']), SubmissionSummary::qty($l['ordered']), $e($l['uom']), SubmissionSummary::qty($l['received']), $e($l['uom']),
            ), $diffs)).'</ul>';
        }
        if (! empty($p['note'])) {
            $html .= "<p>Catatan staf: {$e($p['note'])}</p>";
        }

        return $html;
    }
}
