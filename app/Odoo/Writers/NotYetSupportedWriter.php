<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * Placeholder for stock count (stock.quant in inventory mode, applied after approval). The call is
 * shown in `php artisan odoo:uji-f0`.
 */
class NotYetSupportedWriter implements SubmissionWriter
{
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        throw new OdooException("Writing '{$submission->type->value}' to Odoo is not built yet.");
    }
}
