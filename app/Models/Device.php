<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Device extends Model
{
    use BelongsToTenant;

    /**
     * phone: one staff member; tablet: shared, locked after each input; station: the service station screen;
     * kitchen / bar: the kitchen or bar screen of confirmed guest orders; cashier: the cashier's recap of orders to copy
     * into a cashier not on Odoo 20 yet; pass: the Siap saji screen of dishes out of the kitchen, for waiters to serve;
     * printer: prints kitchen and bar tickets on Bluetooth receipt printers (print_stations: which stations).
     */
    public const KINDS = ['phone', 'tablet', 'station', 'kitchen', 'bar', 'barista', 'pastry', 'cashier', 'pass', 'printer'];

    /** The kitchen screen station each display kind opens on (MenuCategory::STATIONS). */
    public const DISPLAY_STATIONS = ['kitchen' => 'dapur', 'bar' => 'bar', 'barista' => 'barista', 'pastry' => 'pastry'];

    /** Unambiguous characters for codes typed by hand. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $fillable = ['tenant_id', 'outlet_id', 'name', 'kind'];

    protected $hidden = ['token_hash', 'pairing_code_hash'];

    protected function casts(): array
    {
        return [
            'pairing_expires_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
            'print_stations' => 'array',
            'printer_status' => 'array',
            'printer_seen_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function isTablet(): bool
    {
        return $this->kind === 'tablet';
    }

    /** The service station screen: guest orders from the QR, signed in once per shift. */
    public function isStation(): bool
    {
        return $this->kind === 'station';
    }

    /** The cashier's recap screen, signed in once per shift. */
    public function isCashier(): bool
    {
        return $this->kind === 'cashier';
    }

    /** The Siap saji screen at the pass, signed in once per shift. */
    public function isPass(): bool
    {
        return $this->kind === 'pass';
    }

    /** Prints the outlet's kitchen and bar tickets (KitchenTickets), signed in once per shift. */
    public function isPrinter(): bool
    {
        return $this->kind === 'printer';
    }

    /** dapur or bar for a kitchen or bar screen, null for other devices. */
    public function displayStation(): ?string
    {
        return self::DISPLAY_STATIONS[$this->kind] ?? null;
    }

    /** Issues a new short-lived pairing code and invalidates the current device token. */
    public function issuePairingCode(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        $this->forceFill([
            'pairing_code_hash' => self::hash($code),
            'pairing_expires_at' => now()->addMinutes(config('staff.pairing_minutes')),
            'token_hash' => null,
            'revoked_at' => null,
        ])->save();

        return $code;
    }

    /** Consumes the pairing code and returns the long-lived device token (shown once, stored in a cookie). */
    public function completePairing(): string
    {
        $token = Str::random(48);

        $this->forceFill([
            'token_hash' => self::hash($token),
            'pairing_code_hash' => null,
            'pairing_expires_at' => null,
            'paired_at' => now(),
        ])->save();

        return $token;
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public static function hash(string $secret): string
    {
        return hash_hmac('sha256', $secret, config('app.key'));
    }
}
