<?php

namespace App\Customers;

use App\Models\Customer;
use App\Models\StaffMember;

/**
 * What the service station noted about the guest of an order (age group, gender, kind of guest, notes). Only the
 * fields sent change; an empty value clears one, so staff can correct a wrong pick.
 */
class UpdateCustomerProfile
{
    /** @param  array{age_group?: ?string, gender?: ?string, customer_type?: ?string, notes?: ?string}  $profile */
    public function handle(Customer $customer, StaffMember $staff, array $profile): void
    {
        $fields = array_intersect_key($profile, array_flip(['age_group', 'gender', 'customer_type', 'notes']));
        if (! $fields) {
            return;
        }
        if (array_key_exists('notes', $fields)) {
            $fields['notes'] = trim((string) $fields['notes']) ?: null;
        }

        $customer->forceFill([...$fields, 'profile_updated_by' => $staff->id, 'profile_updated_at' => now()])->save();
    }
}
