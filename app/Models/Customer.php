<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A guest of the tenant, known by phone number (62…), for CRM. Name and number come from the guest's QR order
 * (App\Ordering\PlaceGuestOrder); age group, gender, kind of guest and notes from the service station
 * (App\Customers\UpdateCustomerProfile). The labels below are what staff pick from.
 */
class Customer extends Model
{
    use BelongsToTenant;

    public const AGE_GROUPS = ['<18' => 'Di bawah 18', '18-24' => '18–24', '25-34' => '25–34', '35-44' => '35–44', '45-54' => '45–54', '55+' => '55 ke atas'];

    public const GENDERS = ['L' => 'Laki-laki', 'P' => 'Perempuan'];

    public const TYPES = [
        'sendiri' => 'Sendiri',
        'pasangan' => 'Pasangan',
        'keluarga' => 'Keluarga',
        'teman' => 'Rombongan teman',
        'kantor' => 'Kantor / acara',
        'wisatawan' => 'Wisatawan',
    ];

    protected $fillable = [
        'tenant_id', 'phone', 'name', 'age_group', 'gender', 'customer_type', 'notes', 'marketing_consent_at',
        'first_outlet_id', 'last_order_at', 'profile_updated_by', 'profile_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'marketing_consent_at' => 'datetime',
            'last_order_at' => 'datetime',
            'profile_updated_at' => 'datetime',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(GuestOrder::class);
    }

    public function firstOutlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class, 'first_outlet_id');
    }

    /** 6281234567890 → 0812-3456-7890, as staff read it. */
    public static function readablePhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $local = '0'.substr($phone, 2);

        return implode('-', array_filter([substr($local, 0, 4), substr($local, 4, 4), substr($local, 8)]));
    }
}
