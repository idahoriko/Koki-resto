<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The restaurant line (App\BackOffice\ProfitAndLoss::LINES) back office put an Odoo income or expense account on, in
 * place of its automatic line. One per account per tenant; removing it puts the account back on the automatic line.
 */
class AccountMapping extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'odoo_account_id', 'line', 'updated_by'];

    protected function casts(): array
    {
        return ['odoo_account_id' => 'integer'];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
