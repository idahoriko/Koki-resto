<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A table of an outlet, copied from Odoo (restaurant.table, SyncMenu). The QR sticker on it opens /m/{qr_code};
 * that code is the only thing a guest's phone sends, so it is random, unique across tenants, and replaced (never
 * reused) when a sticker must stop working.
 */
class DiningTable extends Model
{
    use BelongsToTenant, HasFactory;

    /** Lowercase letters and digits that do not look alike, readable in a URL. */
    private const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    protected $fillable = [
        'tenant_id', 'outlet_id', 'odoo_table_id', 'odoo_floor_id', 'floor_name', 'number', 'seats', 'qr_code', 'active', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'odoo_table_id' => 'integer',
            'odoo_floor_id' => 'integer',
            'number' => 'integer',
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
        return "Meja {$this->number}";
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
