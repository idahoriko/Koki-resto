<?php

namespace App\Odoo\Writers;

use App\Models\Submission;
use App\Odoo\OdooGateway;

interface SubmissionWriter
{
    /**
     * Must be idempotent: if the document already exists in Odoo for this submission,
     * return it instead of creating another one.
     */
    public function write(Submission $submission, OdooGateway $odoo): OdooResult;
}
