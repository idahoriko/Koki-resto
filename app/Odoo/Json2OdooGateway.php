<?php

namespace App\Odoo;

use Illuminate\Support\Facades\Http;

/**
 * Odoo external JSON-2 API (Odoo 19+): POST /json/2/<model>/<method> with named parameters.
 * Each call runs in its own Odoo transaction, so prefer one action_* method over several calls.
 * API keys expire after at most three months in Odoo 20 and must be rotated.
 */
class Json2OdooGateway implements OdooGateway
{
    public function __construct(private array $config)
    {
        if (empty($config['url']) || empty($config['database']) || empty($config['api_key'])) {
            throw new OdooException('Set ODOO_URL, ODOO_DATABASE, and ODOO_API_KEY to use the json2 Odoo driver.');
        }
    }

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0, array $context = []): array
    {
        $params = ['domain' => $domain, 'fields' => $fields];
        if ($limit) {
            $params['limit'] = $limit;
        }
        if ($context) {
            $params['context'] = $context;
        }

        return $this->call($model, 'search_read', [], $params);
    }

    public function create(string $model, array $values, array $context = []): int
    {
        $ids = $this->call($model, 'create', [], array_filter(['vals_list' => [$values], 'context' => $context]));

        return (int) (is_array($ids) ? $ids[0] : $ids);
    }

    public function call(string $model, string $method, array $ids = [], array $params = []): mixed
    {
        $body = $ids ? ['ids' => array_values($ids), ...$params] : $params;

        $response = Http::timeout($this->config['timeout'] ?? 20)
            ->withHeaders([
                'Authorization' => 'bearer '.$this->config['api_key'],
                'X-Odoo-Database' => $this->config['database'],
                'User-Agent' => 'KOKI-Resto/1.0',
            ])
            ->acceptJson()
            ->asJson()
            ->post(rtrim($this->config['url'], '/')."/json/2/{$model}/{$method}", (object) $body);

        if ($response->failed()) {
            $message = $response->json('message') ?? $response->reason();
            throw new OdooException("Odoo {$response->status()} on {$model}.{$method}: {$message}");
        }

        return $response->json();
    }
}
