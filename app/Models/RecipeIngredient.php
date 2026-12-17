<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Back office's match of an ingredient name in the recipe files (App\Recipes\Names::key) to an Odoo product, to an
 * olahan recipe of the same outlet (recipe_key), or to nothing costed (ignored). factor = product units per one
 * factor_unit of the recipe, for units that do not convert (butir telur to kg).
 */
class RecipeIngredient extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name_key', 'product_id', 'recipe_key', 'ignored', 'factor', 'factor_unit', 'updated_by'];

    protected function casts(): array
    {
        return ['ignored' => 'boolean', 'factor' => 'float'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
