<?php

namespace App\Odoo\Sync;

use App\Models\Outlet;
use App\Models\Supplier;
use App\Odoo\OdooGateway;

/**
 * Copies the tenant's Odoo suppliers (res.partner with supplier_rank > 0) into suppliers. Each outlet
 * company is read on its own, so Odoo's own multi-company rules decide which outlets may use which
 * supplier (a partner without a company, or of a parent company, shows up in several). Run inside the tenant.
 */
class SyncSuppliers
{
    public function __construct(private OdooGateway $odoo) {}

    /** @return int number of suppliers after the sync */
    public function forTenant(): int
    {
        $companies = Outlet::whereNotNull('odoo_company_id')->distinct()->orderBy('odoo_company_id')->pluck('odoo_company_id')
            ->map(fn ($id) => (int) $id)->all();

        // Nothing linked yet: an empty answer here would only mean "not asked", so keep what we have.
        if (! $companies) {
            return 0;
        }

        $found = [];
        foreach ($companies as $company) {
            $rows = $this->odoo->searchRead('res.partner', [['supplier_rank', '>', 0]], ['display_name'], 0, ['allowed_company_ids' => [$company]]);
            foreach ($rows as $row) {
                $found[(int) $row['id']]['name'] = (string) $row['display_name'];
                $found[(int) $row['id']]['companies'][] = $company;
            }
        }

        $now = now();
        foreach ($found as $partnerId => $s) {
            Supplier::updateOrCreate(['odoo_partner_id' => $partnerId], [
                'name' => $s['name'],
                'odoo_company_ids' => $s['companies'],
                'synced_at' => $now,
            ]);
        }

        // Archived or no longer a supplier. Requests keep the supplier name in their payload.
        Supplier::whereNotIn('odoo_partner_id', array_keys($found))->delete();

        return count($found);
    }
}
