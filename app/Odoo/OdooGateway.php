<?php

namespace App\Odoo;

/**
 * The only way the app talks to Odoo. Keep Odoo-version specifics behind this
 * interface and the writers, so an Odoo upgrade or API change touches one place.
 */
interface OdooGateway
{
    /** @return list<array<string, mixed>> */
    /** $context: e.g. ['allowed_company_ids' => [24]] so Odoo reads and writes in the outlet's company. */
    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0, array $context = []): array;

    public function create(string $model, array $values, array $context = []): int;

    /**
     * Run a model method. $ids are the records it runs on (empty for model-level methods);
     * $params are the method's named parameters, e.g. ['fields' => ['name']].
     */
    public function call(string $model, string $method, array $ids = [], array $params = []): mixed;
}
