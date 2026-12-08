<?php

namespace App\Odoo\Writers;

use App\Jobs\SyncMenuForTenant;
use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * A change to the shared list of choices (App\Http\Controllers\MenuOptionController, back office) in Odoo, where the
 * choices are no-variant attributes (product.attribute) and their values (product.attribute.value):
 * - group_create: a group ("pick one" = radio, "any number" = multi) with its values;
 * - value_create: a value at the end of a group;
 * - group_rename, value_rename: a new name, for every dish and outlet;
 * - reorder: the order of a group's values, which guests see on every dish.
 * Attributes have no company in Odoo: one list serves every outlet and brand of the tenant. Afterwards the menu sync
 * copies the list again.
 *
 * Idempotent: a group is found by its name (case aside) among the no-variant attributes, archived ones included,
 * before creating one; a value by its name in its group (unique in Odoo); renames and orders write the same values.
 */
class OptionLibraryWriter implements SubmissionWriter
{
    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $company = $outlet->odoo_pos_company_id ?: $outlet->odoo_company_id
            ?: throw new OdooException("Outlet {$outlet->name} belum dihubungkan ke perusahaan Odoo.");
        $ctx = ['allowed_company_ids' => [(int) $company]];

        $result = match ($p['action']) {
            'group_create' => $this->createGroup($odoo, $p, $ctx),
            'value_create' => $this->addValue($odoo, $p, $ctx),
            'group_rename' => $this->rename($odoo, 'product.attribute', (int) ($p['odoo_attribute_id'] ?? 0), $p['name'], $ctx),
            'value_rename' => $this->rename($odoo, 'product.attribute.value', (int) ($p['odoo_value_id'] ?? 0), $p['name'], $ctx),
            'reorder' => $this->reorder($odoo, $p, $ctx),
            default => throw new OdooException("Perubahan pilihan \"{$p['action']}\" tidak dikenal."),
        };

        SyncMenuForTenant::dispatch($submission->tenant_id);

        return $result;
    }

    private function createGroup(OdooGateway $odoo, array $p, array $ctx): OdooResult
    {
        $name = mb_strtolower($p['name']);
        $found = collect($odoo->searchRead('product.attribute', [['name', 'ilike', $p['name']], ['create_variant', '=', 'no_variant']],
            ['id', 'name', 'active'], 0, [...$ctx, 'active_test' => false]))
            ->first(fn ($a) => mb_strtolower(trim($a['name'])) === $name);

        if ($found) {
            $id = (int) $found['id'];
            if (($found['active'] ?? true) === false) {
                $odoo->call('product.attribute', 'write', [$id], ['vals' => ['active' => true], 'context' => $ctx]);
            }
        } else {
            $id = $odoo->create('product.attribute', [
                'name' => $p['name'],
                'create_variant' => 'no_variant',
                'display_type' => ($p['multi'] ?? false) ? 'multi' : 'radio',
            ], $ctx);
        }

        foreach (array_values($p['values']) as $i => $value) {
            $this->ensureValue($odoo, $id, $value, $i + 1, $ctx);
        }

        return new OdooResult('product.attribute', $id, $p['name']);
    }

    private function addValue(OdooGateway $odoo, array $p, array $ctx): OdooResult
    {
        $attribute = (int) ($p['odoo_attribute_id'] ?? 0) ?: throw new OdooException("Kelompok {$p['group']} belum tersalin dari Odoo.");
        $last = collect($this->values($odoo, $attribute, $ctx))->max('sequence') ?? 0;

        return new OdooResult('product.attribute.value', $this->ensureValue($odoo, $attribute, $p['name'], (int) $last + 1, $ctx), $p['name']);
    }

    private function rename(OdooGateway $odoo, string $model, int $id, string $name, array $ctx): OdooResult
    {
        if (! $id) {
            throw new OdooException("{$name}: pilihan ini belum tersalin dari Odoo.");
        }
        $odoo->call($model, 'write', [$id], ['vals' => ['name' => $name], 'context' => $ctx]);

        return new OdooResult($model, $id, $name);
    }

    private function reorder(OdooGateway $odoo, array $p, array $ctx): OdooResult
    {
        foreach (array_values($p['odoo_value_ids']) as $i => $id) {
            $odoo->call('product.attribute.value', 'write', [(int) $id], ['vals' => ['sequence' => $i + 1], 'context' => $ctx]);
        }

        return new OdooResult('product.attribute', (int) $p['odoo_attribute_id'], $p['group']);
    }

    /** The value of the group with this name (case aside), brought back if archived, or a new one. */
    private function ensureValue(OdooGateway $odoo, int $attribute, string $name, int $sequence, array $ctx): int
    {
        $found = collect($this->values($odoo, $attribute, $ctx))->first(fn ($v) => mb_strtolower(trim($v['name'])) === mb_strtolower($name));
        if ($found) {
            if (($found['active'] ?? true) === false) {
                $odoo->call('product.attribute.value', 'write', [(int) $found['id']], ['vals' => ['active' => true], 'context' => $ctx]);
            }

            return (int) $found['id'];
        }

        return $odoo->create('product.attribute.value', ['attribute_id' => $attribute, 'name' => $name, 'sequence' => $sequence], $ctx);
    }

    private function values(OdooGateway $odoo, int $attribute, array $ctx): array
    {
        return $odoo->searchRead('product.attribute.value', [['attribute_id', '=', $attribute]], ['id', 'name', 'sequence', 'active'], 0,
            [...$ctx, 'active_test' => false]);
    }
}
