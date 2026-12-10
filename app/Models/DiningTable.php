<?php

namespace App\Models;

use App\Ordering\ChannelPrices;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A table of an outlet, copied from Odoo (restaurant.table, SyncMenu), or the outlet's take away QR at the cashier
 * (takeaway: app only, no Odoo table; each order its own bill). The QR sticker on it opens /m/{qr_code};
 * that code is the only thing a guest's phone sends, so it is random, unique across tenants, and replaced (never
 * reused) when a sticker must stop working.
 */
class DiningTable extends Model
{
    use BelongsToTenant, HasFactory;

    /** Lowercase letters and digits that do not look alike, readable in a URL. */
    private const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    protected $fillable = [
        'tenant_id', 'outlet_id', 'odoo_table_id', 'odoo_floor_id', 'floor_name', 'number', 'takeaway', 'channel', 'seats', 'qr_code', 'active', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'odoo_table_id' => 'integer',
            'odoo_floor_id' => 'integer',
            'number' => 'integer',
            'takeaway' => 'boolean',
            'seats' => 'integer',
            'active' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function label(): string
    {
        if ($this->channel) {
            return ChannelPrices::CHANNELS[$this->channel] ?? $this->channel;
        }

        return $this->takeaway ? 'Take Away' : "Meja {$this->number}";
    }

    /** Tables guests sit at, without the outlet's take away QR. */
    public function scopeSeated(Builder $query): void
    {
        $query->where('takeaway', false);
    }

    /**
     * The outlet's take away QR at the cashier, or an ojol platform's QR (staff scan it to enter that platform's
     * order at its prices), made when back office first asks for it.
     */
    public static function takeawayFor(Outlet $outlet, ?string $channel = null): self
    {
        return static::firstOrCreate(['outlet_id' => $outlet->id, 'takeaway' => true, 'channel' => $channel],
            ['number' => 0, 'seats' => 0, 'floor_name' => 'Kasir', 'qr_code' => static::newQrCode(), 'active' => true]);
    }

    public function qrUrl(): string
    {
        return url("/m/{$this->qr_code}");
    }

    /**
     * The table in use behind a QR code, of whichever tenant. The lookup crosses tenants on purpose: the code is the
     * only thing a guest's phone sends. Callers put the table's tenant in context before reading anything else.
     */
    public static function fromQrCode(string $code): ?self
    {
        return static::withoutTenancy()->where('qr_code', $code)->where('active', true)->first();
    }

    /** A code no table of any tenant has. */
    public static function newQrCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 12; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (static::withoutTenancy()->where('qr_code', $code)->exists());

        return $code;
    }
}
