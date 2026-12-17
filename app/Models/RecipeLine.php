<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient of a recipe as written in the file: name, amount, and unit (GR, ML, PORSI ...). */
class RecipeLine extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['tenant_id', 'recipe_id', 'position', 'name', 'qty', 'unit', 'section', 'note'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:4', 'position' => 'integer'];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }
}
