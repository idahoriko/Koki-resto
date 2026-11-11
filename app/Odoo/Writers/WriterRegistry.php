<?php

namespace App\Odoo\Writers;

use App\Submissions\SubmissionType;

class WriterRegistry
{
    public function for(SubmissionType $type): SubmissionWriter
    {
        return app(match ($type) {
            SubmissionType::Waste => WasteWriter::class,
            SubmissionType::PurchaseRequest => PurchaseRequestWriter::class,
            SubmissionType::Receipt, SubmissionType::StockCount => NotYetSupportedWriter::class,
        });
    }
}
