<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A table in use, from its first confirmed order until every bill is paid, the guests moved to another table, or the
 * outlet's manager unlocked it (close_reason). While open, new orders at the table join one of its bills.
 * App\Ordering\TableOccupancy.
 */
class TableSession extends Model
{
    use BelongsToTenant;

    public const PAID = 'paid';

    public const MOVED = 'moved';

    public const UNLOCKED = 'unlocked';

    protected $fillable = ['tenant_id', 'outlet_id', 'dining_table_id', 'opened_at', 'closed_at', 'close_reason', 'closed_by', 'approved_by', 'close_note'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(TableBill::class)->orderBy('number');
    }
}
