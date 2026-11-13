<?php

namespace App\Odoo\Legacy;

use App\Odoo\OdooException;
use Generator;
use Illuminate\Support\Facades\Http;

/**
 * Read-only client for the legacy Odoo 12 (/jsonrpc, execute_kw, user + password).
 * It is a data source for migration, not the target Odoo, so it lives outside OdooGateway.
 * Every method that is not a read is refused here, whatever rights the Odoo user has.
 */
class Odoo12Reader
{
    public const READ_METHODS = ['search_read', 'search_count', 'search', 'read', 'fields_get', 'name_get', 'read_group'];

    private ?int $uid = null;

    /** @var array<string, array<string, ?string>> */
    private array $fieldTypes = [];

    public function __construct(private array $config)
    {
        foreach (['url', 'database', 'username', 'password'] as $key) {
            if (empty($config[$key])) {
                throw new OdooException('Isi ODOO12_URL, ODOO12_DATABASE, ODOO12_USERNAME, dan ODOO12_PASSWORD di .env.');
            }
        }
    }

    public function execute(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        if (! in_array($method, self::READ_METHODS, true)) {
            throw new OdooException("Method {$model}.{$method} diblokir: akses Odoo 12 hanya-baca.");
        }

        return $this->rpc('object', 'execute_kw', [
            $this->config['database'], $this->uid(), $this->config['password'],
            $model, $method, $args, (object) $kwargs,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function searchRead(string $model, array $domain, array $fields = [], int $limit = 0, int $offset = 0, array $context = []): array
    {
        return $this->execute($model, 'search_read', [$domain], array_filter([
            'fields' => $fields, 'limit' => $limit, 'offset' => $offset, 'order' => 'id', 'context' => $context,
        ], fn ($v) => $v !== [] && $v !== 0));
    }

    /** Reads a whole table in pages so large tables do not time out. */
    public function each(string $model, array $domain, array $fields, int $batch = 2000, array $context = []): Generator
    {
        $offset = 0;
        do {
            $rows = $this->searchRead($model, $domain, $fields, $batch, $offset, $context);
            yield from $rows;
            $offset += $batch;
        } while (count($rows) === $batch);
    }

    public function count(string $model, array $domain = []): int
    {
        return (int) $this->execute($model, 'search_count', [$domain]);
    }

    /** @return array<string, ?string> field name => Odoo field type */
    public function fieldTypes(string $model): array
    {
        return $this->fieldTypes[$model] ??= array_map(
            fn ($f) => $f['type'] ?? null,
            $this->execute($model, 'fields_get', [], ['attributes' => ['type']]),
        );
    }

    /** The wanted fields that exist on this model, in the order asked. */
    public function availableFields(string $model, array $wanted): array
    {
        return array_values(array_filter($wanted, fn ($f) => array_key_exists($f, $this->fieldTypes($model))));
    }

    private function uid(): int
    {
        if ($this->uid === null) {
            $uid = $this->rpc('common', 'login', [$this->config['database'], $this->config['username'], $this->config['password']]);
            if (! $uid) {
                throw new OdooException('Login Odoo 12 gagal: cek ODOO12_DATABASE, ODOO12_USERNAME, dan ODOO12_PASSWORD.');
            }
            $this->uid = (int) $uid;
        }

        return $this->uid;
    }

    private function rpc(string $service, string $method, array $args): mixed
    {
        $response = Http::timeout($this->config['timeout'] ?? 60)
            ->acceptJson()
            ->post(rtrim($this->config['url'], '/').'/jsonrpc', [
                'jsonrpc' => '2.0',
                'method' => 'call',
                'params' => ['service' => $service, 'method' => $method, 'args' => $args],
                'id' => random_int(1, PHP_INT_MAX),
            ]);

        if ($response->failed()) {
            throw new OdooException("Odoo 12 HTTP {$response->status()} pada {$service}.{$method}");
        }

        if ($error = $response->json('error')) {
            throw new OdooException(trim($error['data']['message'] ?? $error['message'] ?? 'Kesalahan Odoo 12'));
        }

        return $response->json('result');
    }
}
