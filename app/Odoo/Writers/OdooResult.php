<?php

namespace App\Odoo\Writers;

final readonly class OdooResult
{
    public function __construct(
        public string $model,
        public int $id,
        public ?string $name,
    ) {}
}
