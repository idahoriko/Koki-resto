<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A value of a group of choices: an Odoo product.attribute.value such as "Medium Rare" or "Saus dipisah". */
class OptionValue extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'option_group_id', 'odoo_value_id', 'name', 'sequence', 'active'];

    protected function casts(): array
    {
        return ['odoo_value_id' => 'integer', 'sequence' => 'integer', 'active' => 'boolean'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(OptionGroup::class, 'option_group_id');
    }
}
