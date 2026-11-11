<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Placeholder for receipt and stock count. Their Odoo calls differ between versions
 * (move quantities, inventory mode), so they are built in F0/F1 against the chosen version.
 */
class NotYetSupportedWriter implements SubmissionWriter
{
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        throw new OdooException("Writing '{$submission->type->value}' to Odoo is not built yet.");
    }
}
