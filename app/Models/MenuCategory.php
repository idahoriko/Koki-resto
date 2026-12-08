<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An Odoo POS category (SyncMenu). station decides where its items are prepared: the kitchen, bar, barista or pastry
 * screen (barista and pastry: Senyawa's drinks and food at Obonk Solo, chosen by back office).
 * A sync picks a default from the name; once back office chooses (station_set_by_user) the sync leaves it.
 */
class MenuCategory extends Model
{
    use BelongsToTenant, HasFactory;

    public const STATIONS = ['dapur', 'bar', 'barista', 'pastry'];

    public const STATION_LABELS = ['dapur' => 'Dapur', 'bar' => 'Bar', 'barista' => 'Barista', 'pastry' => 'Pastry'];

    protected $fillable = ['tenant_id', 'odoo_pos_category_id', 'name', 'sequence', 'station', 'station_set_by_user', 'active'];

    protected function casts(): array
    {
        return [
            'odoo_pos_category_id' => 'integer',
            'sequence' => 'integer',
            'station_set_by_user' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }

    /** Drinks go to the bar, everything else to the kitchen ("Steak" is not "tea"; "Milk Shake" and "Mocktail" are drinks). */
    public static function defaultStation(string $name): string
    {
        return preg_match('/\b(minum\w*|jus|juice|kopi|coffee|teh|tea|drinks?|beverages?|bar|shakes?|floats?|squash|mocktails?|espresso|latte|milk|seduhan)\b/i', $name)
            ? 'bar' : 'dapur';
    }
}
