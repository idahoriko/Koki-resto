<?php

namespace App\Odoo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Odoo external API over /jsonrpc (execute_kw). Odoo 19 adds the JSON-2 API and plans to
 * retire this endpoint; when the target version is fixed, add a Json2OdooGateway and switch
 * the binding. Nothing else in the app should need to change.
 */
class JsonRpcOdooGateway implements OdooGateway
{
    public function __construct(private array $config) {}

    public function searchRead(string $model, array $domain, array $fields = ['id'], int $limit = 0): array
    {
        return $this->call($model, 'search_read', [$domain], ['fields' => $fields, 'limit' => $limit]);
    }

    public function create(string $model, array $values): int
    {
        return (int) $this->call($model, 'create', [$values]);
    }

    public function call(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        return $this->rpc('object', 'execute_kw', [
            $this->config['database'], $this->uid(), $this->config['api_key'],
            $model, $method, $args, (object) $kwargs,
        ]);
    }

    private function uid(): int
    {
        return Cache::remember('odoo.uid.'.md5($this->config['url'].$this->config['username']), 3600, function () {
            $uid = $this->rpc('common', 'login', [
                $this->config['database'], $this->config['username'], $this->config['api_key'],
            ]);

            if (! $uid) {
                throw new OdooException('Odoo login failed: check ODOO_USERNAME and ODOO_API_KEY.');
            }

            return (int) $uid;
        });
    }

    private function rpc(string $service, string $method, array $args): mixed
    {
        $response = Http::timeout($this->config['timeout'])
            ->acceptJson()
            ->post(rtrim($this->config['url'], '/').'/jsonrpc', [
                'jsonrpc' => '2.0',
                'method' => 'call',
                'params' => ['service' => $service, 'method' => $method, 'args' => $args],
                'id' => random_int(1, PHP_INT_MAX),
            ]);

        if ($response->failed()) {
            throw new OdooException("Odoo HTTP {$response->status()} on {$service}.{$method}");
        }

        if ($error = $response->json('error')) {
            $message = $error['data']['message'] ?? $error['message'] ?? 'Unknown Odoo error';
            throw new OdooException("Odoo error on {$service}.{$method}: {$message}");
        }

        return $response->json('result');
    }
}
