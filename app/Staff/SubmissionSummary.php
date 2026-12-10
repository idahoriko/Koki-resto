<?php

namespace App\Staff;

use App\Models\Submission;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Support\Carbon;

/** Plain-language lines for staff screens. No Odoo terms. */
class SubmissionSummary
{
    public static function for(Submission $s): array
    {
        $p = $s->payload;

        $title = match ($s->type) {
            SubmissionType::Waste => 'Waste · '.($p['product_name'] ?? 'bahan').' '.self::qty($p['quantity'] ?? 0).' '.($p['uom'] ?? ''),
            SubmissionType::Receipt => 'Terima '.($p['origin'] ?? $p['picking_name'] ?? 'barang').' · '.count($p['lines'] ?? []).' barang'
                .(! empty($p['differences']) ? " · {$p['differences']} selisih" : ''),
            SubmissionType::StockCount => 'Hitung stok · '.count($p['lines'] ?? []).' barang',
            SubmissionType::PurchaseRequest => 'Minta barang · '.count($p['lines'] ?? []).' barang'
                .(isset($p['needed_by']) ? ' · untuk '.self::day($p['needed_by'], 'j M') : ''),
            SubmissionType::TableBill => 'Tagihan '.($p['table'] ?? 'meja').' · '.($p['summary'] ?? 'menu keluar'),
            SubmissionType::TableBillVoid => 'Batal di tagihan '.($p['table'] ?? 'meja').' · '.($p['summary'] ?? 'menu'),
            SubmissionType::TableMove => 'Pindah meja · '.($p['summary'] ?? 'tagihan'),
            SubmissionType::TableChange => 'Meja · '.($p['summary'] ?? 'ubah denah'),
            SubmissionType::MenuChange => 'Menu · '.($p['summary'] ?? 'ubah menu'),
            SubmissionType::OptionChange => 'Pilihan · '.($p['summary'] ?? 'ubah daftar pilihan'),
        };

        return [
            'id' => $s->id,
            'title' => trim($title),
            'who' => $s->staffMember?->name ?? $s->user?->name,
            // When staff recorded it; a queued input may have arrived later.
            'at' => ($s->recorded_at ?? $s->created_at)->timezone(config('app.display_timezone'))->format('H.i'),
            'status' => self::status($s->status, $s->decision_note),
        ];
    }

    public static function status(SubmissionStatus $status, ?string $note = null): array
    {
        return match ($status) {
            SubmissionStatus::Held => ['key' => 'wait', 'label' => 'Menunggu persetujuan'],
            SubmissionStatus::Pending, SubmissionStatus::Sending => ['key' => 'sync', 'label' => 'Sedang dikirim'],
            SubmissionStatus::Sent => ['key' => 'ok', 'label' => 'Tercatat'],
            SubmissionStatus::Failed => ['key' => 'bad', 'label' => 'Gagal, back office dicek'],
            SubmissionStatus::Rejected => ['key' => 'bad', 'label' => $note ? "Ditolak: {$note}" : 'Ditolak'],
        };
    }

    /** A Y-m-d date in Indonesian, e.g. "Senin, 16 Nov". */
    public static function day(string $date, string $format = 'l, j M'): string
    {
        return Carbon::createFromFormat('!Y-m-d', $date)->locale('id')->translatedFormat($format);
    }

    public static function qty(float|int|string $q): string
    {
        return rtrim(rtrim(number_format((float) $q, 3, ',', '.'), '0'), ',');
    }
}
