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
            SubmissionType::Receipt => ReceiptWriter::class,
            SubmissionType::StockCount => StockCountWriter::class,
            SubmissionType::TableBill => TableBillWriter::class,
            SubmissionType::TableBillVoid => TableBillVoidWriter::class,
            SubmissionType::TableMove => TableMoveWriter::class,
            SubmissionType::TableChange => TableLayoutWriter::class,
            SubmissionType::MenuChange => MenuChangeWriter::class,
            SubmissionType::OptionChange => OptionLibraryWriter::class,
        });
    }
}
