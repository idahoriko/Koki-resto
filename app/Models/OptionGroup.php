<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of the tenant's shared list of choices for dishes: an Odoo no-variant attribute (product.attribute) such
 * as doneness, sauce or quick notes, copied by SyncMenu. multi: guests may pick any number of its values (quick notes,
 * add-ons); otherwise exactly one. Which values a dish offers, and their extra price, is set on the dish.
 */
class OptionGroup extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'odoo_attribute_id', 'name', 'multi', 'sequence', 'active'];

    protected function casts(): array
    {
        return ['odoo_attribute_id' => 'integer', 'multi' => 'boolean', 'sequence' => 'integer', 'active' => 'boolean'];
    }

    /** The group's values in use, in the order guests see them. */
    public function values(): HasMany
    {
        return $this->hasMany(OptionValue::class)->where('active', true)->orderBy('sequence')->orderBy('id');
    }
}
