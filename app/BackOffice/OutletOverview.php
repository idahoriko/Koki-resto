<?php

namespace App\BackOffice;

use App\Models\ExpectedReceipt;
use App\Models\GuestOrderCancellation;
use App\Models\Outlet;
use App\Models\Submission;
use App\Staff\SubmissionSummary;
use App\Submissions\SubmissionStatus;
use App\Submissions\SubmissionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The back office home (layout D): one card per outlet and the list of what needs attention.
 *
 * Read from the app's own copies only (submissions, expected_receipts), a handful of tenant-scoped queries for all
 * outlets. Days and weeks are WIB (config('app.display_timezone')) and follow recorded_at, so an input kept on a
 * device without signal counts on the day staff recorded it. Money comes from values the server worked out.
 */
class OutletOverview
{
    /** Deliveries that differ from the order stay on the list this many days, so purchasing can follow up. */
    private const DIFFERENCE_DAYS = 7;

    private const APPROVED = [SubmissionStatus::Pending, SubmissionStatus::Sending, SubmissionStatus::Sent, SubmissionStatus::Failed];

    private Carbon $now;

    private Carbon $today;

    private Carbon $week;

    public function __construct()
    {
        $this->now = now(config('app.display_timezone'));
        $this->today = $this->now->copy()->startOfDay();
        $this->week = $this->now->copy()->startOfWeek();
    }

    public function build(): array
    {
        $outlets = Outlet::orderBy('brand')->orderBy('name')->get(['id', 'name', 'brand']);
        $ids = $outlets->pluck('id');

        $held = Submission::with(['outlet:id,name', 'staffMember:id,name'])->where('status', SubmissionStatus::Held)
            ->orderBy('recorded_at')->get();
        $failed = Submission::with(['outlet:id,name', 'staffMember:id,name'])->where('status', SubmissionStatus::Failed)
            ->orderBy('recorded_at')->get();
        $wasteToday = $this->wasteSince($ids, $this->today);
        $wasteWeek = $this->wasteSince($ids, $this->week);
        $counts = $this->latestCounts();
        $receipts = Submission::with(['outlet:id,name', 'staffMember:id,name'])->where('type', SubmissionType::Receipt)
            ->where('status', '!=', SubmissionStatus::Rejected)
            ->where('recorded_at', '>=', $this->today->copy()->subDays(self::DIFFERENCE_DAYS - 1)->utc())
            ->orderBy('recorded_at')->get();
        $open = ExpectedReceipt::with('outlet:id,name')->whereNull('submission_id')
            ->where(fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<', $this->today->copy()->addDay()->utc()))
            ->orderBy('scheduled_at')->get();
        $late = $open->filter(fn (ExpectedReceipt $r) => $r->scheduled_at?->lt($this->today));
        // Dishes cancelled in the kitchen or at the cashier today; guests' own cancellations and refusals are on the report.
        $cancelled = GuestOrderCancellation::whereIn('stage', ['dapur', 'kasir', 'kasir_odoo'])
            ->where('happened_at', '>=', $this->today->copy()->utc())->get(['outlet_id', 'stage', 'qty', 'value']);

        $cards = $outlets->map(function (Outlet $o) use ($held, $failed, $wasteToday, $wasteWeek, $counts, $receipts, $open, $late, $cancelled) {
            $count = $counts->get($o->id);
            $flag = $count ? $this->countFlag($count) : null;
            $doneToday = $receipts->where('outlet_id', $o->id)->filter(fn (Submission $s) => $s->recorded_at->gte($this->today))->count();
            $deliveries = [
                'done' => $doneToday,
                'due' => $doneToday + $open->where('outlet_id', $o->id)->count(),
                'late' => $late->where('outlet_id', $o->id)->count(),
            ];
            $card = [
                'id' => $o->id,
                'name' => $o->name,
                'brand' => $o->brand,
                'held' => $held->where('outlet_id', $o->id)->count(),
                'failed' => $failed->where('outlet_id', $o->id)->count(),
                'waste_today' => $wasteToday[$o->id] ?? 0,
                'waste_week' => $wasteWeek[$o->id] ?? 0,
                'count' => $this->countStatus($count),
                'count_flag' => $flag,
                'deliveries' => $deliveries,
                'cancelled' => [
                    'qty' => (int) $cancelled->where('outlet_id', $o->id)->sum('qty'),
                    'value' => (int) round($cancelled->where('outlet_id', $o->id)->sum('value')),
                    'unapproved' => $cancelled->where('outlet_id', $o->id)->where('stage', 'kasir_odoo')->count(),
                ],
            ];

            return [...$card, 'alert' => $card['failed'] > 0
                || $flag !== null
                || $card['waste_today'] > config('odoo.waste_approval_threshold')
                || $deliveries['late'] > 0
                || $card['cancelled']['unapproved'] > 0
                || $card['held'] > 1];
        });

        return [
            'date' => $this->now->locale('id')->translatedFormat('l, j F Y'),
            'outlets' => $cards->values()->all(),
            'attention' => [
                ...$failed->map(fn (Submission $s) => [
                    'kind' => 'failed',
                    ...$this->input($s),
                    'error' => $s->last_error,
                ]),
                ...$held->map(fn (Submission $s) => ['kind' => 'held', ...$this->input($s)]),
                ...$late->map(fn (ExpectedReceipt $r) => [
                    'kind' => 'late',
                    'id' => (string) $r->id,
                    'outlet' => $r->outlet?->name,
                    'title' => 'Kiriman '.($r->origin ?? $r->name).' dari '.($r->supplier ?? 'supplier'),
                    'detail' => 'Dijadwalkan '.$this->when($r->scheduled_at, 'l, j M H.i').', belum diterima outlet',
                ]),
                ...$receipts->filter(fn (Submission $s) => ($s->payload['differences'] ?? 0) > 0)->reverse()
                    ->map(fn (Submission $s) => $this->difference($s)),
            ],
            'thresholds' => [
                'photo' => config('odoo.waste_photo_threshold'),
                'approval' => config('odoo.waste_approval_threshold'),
            ],
        ];
    }

    /**
     * Waste value per outlet recorded since $from, excluding rejected inputs (held ones count: the goods are gone).
     *
     * @return array<int, int> outlet id => rupiah
     */
    public function wasteSince(Collection $outletIds, Carbon $from): array
    {
        return Submission::where('type', SubmissionType::Waste)
            ->whereIn('outlet_id', $outletIds)
            ->where('status', '!=', SubmissionStatus::Rejected)
            ->where('recorded_at', '>=', $from->copy()->utc())
            ->get(['outlet_id', 'payload'])
            ->groupBy('outlet_id')
            ->map(fn ($rows) => (int) $rows->sum(fn ($r) => $r->payload['estimated_value'] ?? 0))
            ->all();
    }

    public function startOfWeek(): Carbon
    {
        return $this->week->copy();
    }

    /** The latest stock count recorded this week per outlet, rejected ones aside. */
    private function latestCounts(): Collection
    {
        return Submission::where('type', SubmissionType::StockCount)
            ->where('status', '!=', SubmissionStatus::Rejected)
            ->where('recorded_at', '>=', $this->week->copy()->utc())
            ->orderBy('recorded_at')
            ->get()
            ->keyBy('outlet_id');
    }

    private function countStatus(?Submission $count): array
    {
        return match ($count?->status) {
            null => ['key' => 'wait', 'label' => 'Hitung stok belum'],
            SubmissionStatus::Held => ['key' => 'wait', 'label' => 'Hitung stok menunggu persetujuan'],
            SubmissionStatus::Pending, SubmissionStatus::Sending => ['key' => 'wait', 'label' => 'Hitung stok sedang dikirim'],
            SubmissionStatus::Sent => ['key' => 'ok', 'label' => 'Hitung stok ✓ '.$this->when($count->recorded_at, 'l')],
            SubmissionStatus::Failed => ['key' => 'bad', 'label' => 'Hitung stok gagal ke Odoo'],
        };
    }

    /**
     * The flagged line with the largest value difference of an approved count. A held count is left to the approval
     * inbox, which shows it against Odoo with every earlier input (StockCountBaseline); approving stores that.
     */
    private function countFlag(Submission $count): ?string
    {
        if (! in_array($count->status, self::APPROVED, true)) {
            return null;
        }

        $line = collect($count->payload['lines'] ?? [])->where('flagged', true)
            ->sortByDesc(fn ($l) => abs($l['value_difference'] ?? 0))->first();

        return $line ? 'Selisih '.$line['product_name'].' '.self::signed($line['difference']).' '.$line['uom'] : null;
    }

    /** Common fields of an input on the attention list. */
    private function input(Submission $s): array
    {
        $p = $s->payload;

        return [
            'id' => $s->id,
            'outlet' => $s->outlet?->name,
            'title' => SubmissionSummary::for($s)['title'],
            'type' => $s->type->value,
            'value' => match ($s->type) {
                SubmissionType::Waste, SubmissionType::PurchaseRequest => isset($p['estimated_value']) ? (int) $p['estimated_value'] : null,
                SubmissionType::StockCount => isset($p['total_value_difference']) ? (int) $p['total_value_difference'] : null,
                SubmissionType::Receipt, SubmissionType::TableBill, SubmissionType::TableBillVoid, SubmissionType::TableMove, SubmissionType::TableChange, SubmissionType::MenuChange, SubmissionType::OptionChange => null,
            },
            'when' => ($s->staffMember?->name ?? 'Back office').', '.$this->when($s->recorded_at, 'l j M H.i'),
        ];
    }

    /** A recorded delivery that differs from the order, in words for purchasing. */
    private function difference(Submission $s): array
    {
        $p = $s->payload;
        $lines = collect($p['lines'] ?? [])->filter(fn ($l) => ($l['difference'] ?? 0) != 0);
        $short = $lines->contains(fn ($l) => $l['difference'] < 0);

        return [
            'kind' => 'difference',
            'id' => $s->id,
            'outlet' => $s->outlet?->name,
            'title' => 'Kiriman '.($p['origin'] ?? $p['picking_name'] ?? '').' dari '.($p['supplier'] ?? 'supplier').' beda dari pesanan',
            'detail' => $lines->map(fn ($l) => $l['product'].' '.($l['difference'] < 0 ? 'kurang ' : 'lebih ')
                .SubmissionSummary::qty(abs($l['difference'])).' '.$l['uom'])->implode(' · '),
            // ReceiptWriter validates with a backorder for what did not come.
            'note' => $short && $s->status === SubmissionStatus::Sent ? 'Sisa pesanan menjadi kiriman susulan di Odoo.' : null,
            'when' => 'Diterima '.($s->staffMember?->name ?? 'outlet').', '.$this->when($s->recorded_at, 'l j M H.i'),
        ];
    }

    private function when(?Carbon $at, string $format): string
    {
        return $at ? $at->copy()->timezone(config('app.display_timezone'))->locale('id')->translatedFormat($format) : '-';
    }

    /** −2,1 or +0,5, with a real minus sign. */
    private static function signed(float|int $q): string
    {
        return ($q < 0 ? '−' : '+').SubmissionSummary::qty(abs($q));
    }
}
