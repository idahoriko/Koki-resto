<?php

namespace App\Odoo\Writers;

use App\Jobs\SyncMenuForTenant;
use App\Models\Submission;
use App\Odoo\OdooException;
use App\Odoo\OdooGateway;

/**
 * A change to the menu (App\Ordering\MenuEditor: the outlet manager's or back office's) in Odoo, where the cashier bills from:
 * - create: a POS product (consumable, in the POS category, with the outlet's taxes, the guests' description and the
 *   choices picked on the form, or those of the dish it was modelled on, extra prices included) and its fixed price in
 *   the cashier's pricelist;
 * - update: name, description (for guests: public and sales description), POS category, the pricelist price, and/or
 *   the choices (attribute lines of no-variant attributes, their values, extra prices and order);
 * - archive: the product is archived, so it leaves the cashier and the guest menu.
 * Then a note on the product says what changed and who asked and approved it (or which back office user changed it),
 * and the menu sync copies the menu again.
 *
 * Idempotent: a created product carries APP:<submission> in its internal notes and is found by it before creating
 * another; the pricelist line is looked up by product; choices are worked out from the state wanted; writes repeat the
 * same values; the note is posted once.
 * Menu products are shared by the cashiers that sell them; archiving affects them all (only Solo has one so far).
 */
class MenuChangeWriter implements SubmissionWriter
{
    use WritesIdempotently;

    public function write(Submission $submission, OdooGateway $odoo): OdooResult
    {
        $p = $submission->payload;
        $outlet = $submission->outlet;
        $company = $outlet->odoo_pos_company_id ?: $outlet->odoo_company_id
            ?: throw new OdooException("Outlet {$outlet->name} belum dihubungkan ke perusahaan Odoo.");
        $ctx = ['allowed_company_ids' => [(int) $company]];
        $values = $p['values'] ?? [];

        $template = match ($p['action']) {
            'create' => $this->create($odoo, $submission, $values, $ctx),
            'update', 'archive' => (int) ($p['odoo_template_id'] ?? 0) ?: throw new OdooException("{$p['name']} belum tersalin dari kasir Odoo."),
            default => throw new OdooException("Perubahan menu \"{$p['action']}\" tidak dikenal."),
        };

        if ($p['action'] === 'update' && $fields = $this->fields($values)) {
            $odoo->call('product.template', 'write', [$template], ['vals' => $fields, 'context' => $ctx]);
        }
        if ($p['action'] === 'archive') {
            $odoo->call('product.template', 'write', [$template], ['vals' => ['active' => false], 'context' => $ctx]);
        }
        if (isset($values['options'])) {
            $this->applyOptions($odoo, $template, $values['options'], $ctx);
        }
        if (isset($values['price'])) {
            $this->price($odoo, $outlet->odoo_pos_config_id, $template, (float) $values['price'], $ctx);
        }
        $this->note($odoo, $submission, $template, $ctx);

        SyncMenuForTenant::dispatch($submission->tenant_id);

        return new OdooResult('product.template', $template, $values['name'] ?? $p['name']);
    }

    private function create(OdooGateway $odoo, Submission $submission, array $values, array $ctx): int
    {
        $ref = $this->ref($submission);
        $found = $odoo->searchRead('product.template', [['description', 'ilike', $ref]], ['id'], 1, [...$ctx, 'active_test' => false]);
        if ($found) {
            return (int) $found[0]['id'];
        }

        // Without choices picked on the form (applyOptions, after), those of the dish it was modelled on, as no-variant
        // attribute lines; their extra prices and the order guests pick from (Rare to Well Done) follow below.
        $source = isset($values['options']) ? 0 : (int) ($submission->payload['like']['odoo_template_id'] ?? 0);
        $lines = $source ? $odoo->searchRead('product.template.attribute.line', [['product_tmpl_id', '=', $source]], ['attribute_id', 'value_ids'], 0, $ctx) : [];
        $choices = $source ? $odoo->searchRead('product.template.attribute.value', [['product_tmpl_id', '=', $source]],
            ['product_attribute_value_id', 'price_extra', 'sequence'], 0, $ctx) : [];

        $id = $odoo->create('product.template', [
            ...$this->fields($values),
            'type' => 'consu',
            'sale_ok' => true,
            'purchase_ok' => false,
            'available_in_pos' => true,
            'list_price' => (float) $values['price'],
            'taxes_id' => [[6, 0, array_map('intval', $values['tax_ids'] ?? [])]],
            'description' => "Dibuat dari aplikasi KOKI Resto ({$ref})",
            'attribute_line_ids' => array_map(fn ($l) => [0, 0, [
                'attribute_id' => self::id($l['attribute_id']),
                'value_ids' => [[6, 0, array_map('intval', (array) $l['value_ids'])]],
            ]], $lines),
        ], $ctx);

        foreach ($choices as $choice) {
            $copy = array_filter([
                'price_extra' => (float) ($choice['price_extra'] ?? 0) ?: null,
                'sequence' => isset($choice['sequence']) ? (int) $choice['sequence'] : null,
            ], fn ($v) => $v !== null);
            $value = $copy ? ($odoo->searchRead('product.template.attribute.value', [
                ['product_tmpl_id', '=', $id], ['product_attribute_value_id', '=', self::id($choice['product_attribute_value_id'])],
            ], ['id'], 1, $ctx)[0] ?? null) : null;
            if ($value) {
                $odoo->call('product.template.attribute.value', 'write', [(int) $value['id']], ['vals' => $copy, 'context' => $ctx]);
            }
        }

        return $id;
    }

    /**
     * The dish's choices as the form left them ($options: MenuEditor's payload, in the shared list's order): one
     * attribute line per group with the values picked; lines of no-variant attributes no longer picked are removed (Odoo
     * archives a line or value already sold instead of deleting it); each value's extra price (before tax) and place.
     * Lines of attributes that make variants are left alone.
     */
    private function applyOptions(OdooGateway $odoo, int $template, array $options, array $ctx): void
    {
        $lines = collect($odoo->searchRead('product.template.attribute.line', [['product_tmpl_id', '=', $template]],
            ['attribute_id', 'value_ids', 'sequence'], 0, $ctx))->keyBy(fn ($l) => self::id($l['attribute_id']));
        $wanted = collect($options)->keyBy(fn ($o) => (int) $o['attribute_id']);
        $noVariant = $lines->isEmpty() ? [] : array_map(fn ($a) => (int) $a['id'], $odoo->searchRead('product.attribute',
            [['id', 'in', $lines->keys()->all()], ['create_variant', '=', 'no_variant']], ['id'], 0, [...$ctx, 'active_test' => false]));

        $commands = [];
        foreach (array_values($options) as $i => $option) {
            $ids = array_map(fn ($v) => (int) $v['value_id'], $option['values']);
            $line = $lines->get((int) $option['attribute_id']);
            if (! $line) {
                $commands[] = [0, 0, ['attribute_id' => (int) $option['attribute_id'], 'value_ids' => [[6, 0, $ids]], 'sequence' => $i]];

                continue;
            }
            $current = array_map('intval', (array) $line['value_ids']);
            sort($current);
            $sorted = $ids;
            sort($sorted);
            $vals = array_filter([
                'value_ids' => $current === $sorted ? null : [[6, 0, $ids]],
                'sequence' => (int) ($line['sequence'] ?? -1) === $i ? null : $i,
            ], fn ($v) => $v !== null);
            if ($vals) {
                $odoo->call('product.template.attribute.line', 'write', [(int) $line['id']], ['vals' => $vals, 'context' => $ctx]);
            }
        }
        foreach ($lines as $attribute => $line) {
            if (! $wanted->has($attribute) && in_array($attribute, $noVariant, true)) {
                $commands[] = [2, (int) $line['id']];
            }
        }
        if ($commands) {
            $odoo->call('product.template', 'write', [$template], ['vals' => ['attribute_line_ids' => $commands], 'context' => $ctx]);
        }

        // Each value's extra price and the order guests pick from, on the product's active choices.
        $choices = collect($odoo->searchRead('product.template.attribute.value', [['product_tmpl_id', '=', $template]],
            ['product_attribute_value_id', 'price_extra', 'sequence', 'ptav_active'], 0, $ctx))
            ->filter(fn ($v) => $v['ptav_active'] ?? true)
            ->keyBy(fn ($v) => self::id($v['product_attribute_value_id']));
        foreach ($options as $option) {
            foreach (array_values($option['values']) as $j => $value) {
                $choice = $choices->get((int) $value['value_id'])
                    ?? throw new OdooException("Pilihan {$option['name']} {$value['name']} belum muncul di produk Odoo.");
                $vals = array_filter([
                    'price_extra' => (float) ($choice['price_extra'] ?? 0) === (float) $value['extra'] ? null : (float) $value['extra'],
                    'sequence' => (int) ($choice['sequence'] ?? -1) === $j + 1 ? null : $j + 1,
                ], fn ($v) => $v !== null);
                if ($vals) {
                    $odoo->call('product.template.attribute.value', 'write', [(int) $choice['id']], ['vals' => $vals, 'context' => $ctx]);
                }
            }
        }
    }

    /** The product fields a change touches: the guests read the public description, the sales one is its fallback. */
    private function fields(array $values): array
    {
        return array_filter([
            'name' => $values['name'] ?? null,
            ...(array_key_exists('description', $values) ? ['description_sale' => $values['description'] ?? '', 'public_description' => $values['description'] ?? ''] : []),
            'pos_categ_ids' => isset($values['odoo_pos_category_id']) ? [[6, 0, [(int) $values['odoo_pos_category_id']]]] : null,
        ], fn ($v) => $v !== null);
    }

    /** The dish's fixed price in the outlet cashier's pricelist, which the cashier and the guest menu both use. */
    private function price(OdooGateway $odoo, ?int $config, int $template, float $price, array $ctx): void
    {
        $pos = $config ? ($odoo->searchRead('pos.config', [['id', '=', $config]], ['pricelist_id'], 1, $ctx)[0] ?? null) : null;
        $pricelist = $pos ? self::id($pos['pricelist_id'] ?? null) : 0;
        if (! $pricelist) {
            throw new OdooException('Kasir outlet ini belum punya daftar harga di Odoo.');
        }

        $item = $odoo->searchRead('product.pricelist.item', [
            ['pricelist_id', '=', $pricelist], ['product_tmpl_id', '=', $template], ['applied_on', '=', '1_product'],
        ], ['id'], 1, $ctx)[0] ?? null;
        if ($item) {
            $odoo->call('product.pricelist.item', 'write', [(int) $item['id']], ['vals' => ['compute_price' => 'fixed', 'fixed_price' => $price], 'context' => $ctx]);
        } else {
            $odoo->create('product.pricelist.item', [
                'pricelist_id' => $pricelist, 'product_tmpl_id' => $template, 'applied_on' => '1_product', 'compute_price' => 'fixed', 'fixed_price' => $price,
            ], $ctx);
        }
    }

    private function note(OdooGateway $odoo, Submission $submission, int $template, array $ctx): void
    {
        $ref = $this->ref($submission);
        $noted = $odoo->searchRead('mail.message', [['model', '=', 'product.template'], ['res_id', '=', $template], ['body', 'ilike', $ref]], ['id'], 1, $ctx);
        if ($noted) {
            return;
        }
        $p = $submission->payload;
        // A manager asks (and back office approves what needs it); back office changes the menu itself.
        $who = ! empty($p['back_office'])
            ? "oleh {$p['requested_by']} (back office)"
            : "diminta {$p['requested_by']}".(isset($p['approved_by']) ? " · disetujui {$p['approved_by']}" : '');
        $odoo->call('product.template', 'message_post', [$template], [
            'body' => "Diubah dari aplikasi KOKI Resto: {$p['summary']} · {$who} ({$ref})",
            'message_type' => 'comment',
            'subtype_xmlid' => 'mail.mt_note',
            'context' => $ctx,
        ]);
    }

    /** Id of a many2one value ([id, name], or an id). */
    private static function id(mixed $value): int
    {
        return is_array($value) ? (int) ($value[0] ?? 0) : (int) $value;
    }
}
