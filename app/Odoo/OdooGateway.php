<?php

namespace App\Odoo;

/**
 * The only way the app talks to Odoo. Keep Odoo-version specifics behind this
 * interface and the writers, so an Odoo upgrade or API change touches one place.
 */
interface OdooGateway
{
    /** @return list<array<string, mixed>> */
    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0): array;

    public function create(string $model, array $values): int;

    public function call(string $model, string $method, array $args = [], array $kwargs = []): mixed;
}
