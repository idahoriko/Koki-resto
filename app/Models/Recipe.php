<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A standard recipe from back office's files: a dish (menu), something the outlet makes for other recipes (olahan),
 * or what the central kitchen makes (produksi, no outlet). HPP comes from App\Recipes\RecipeCosting.
 */
class Recipe extends Model
{
    use BelongsToTenant;

    public const KINDS = ['menu' => 'Menu', 'olahan' => 'Olahan outlet', 'produksi' => 'Produksi dapur pusat'];

    protected $fillable = [
        'tenant_id', 'outlet_id', 'source_key', 'source_file', 'sheet', 'name', 'variant', 'note', 'kind', 'active',
        'yield_qty', 'yield_unit', 'menu_item_id', 'menu_options', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'yield_qty' => 'decimal:4',
            'menu_options' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RecipeLine::class)->orderBy('position');
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
