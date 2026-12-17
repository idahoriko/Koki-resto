<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standard recipes for food cost (finance stage L3, 17 Des 2026), imported from back office's Excel files
 * (tools/resep/baca_resep.py, `php artisan koki:impor-resep`): one book per outlet, and the central kitchen's
 * (outlet_id null). Priced in the app from the Odoo cost of each ingredient (App\Recipes\RecipeCosting); not yet
 * written to Odoo (BoM kit, F3).
 *
 * - recipes.kind: menu (sold), olahan (made in the outlet and used in other recipes), produksi (central kitchen).
 * - recipes.source_key: the recipe's place in its file (sheet, version, name, occurrence), so importing again updates.
 * - recipes.reviewed_at: back office changed the recipe's menu, version, kind, or yield; importing again keeps them.
 * - recipe_ingredients: back office's match of an ingredient name (as written in the files, normalized) to an Odoo
 *   product or an olahan recipe, or "not costed" (e.g. tap water), with the product amount per recipe unit when the
 *   units cannot be converted (1 butir telur = 0,06 kg).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('source_key', 40);
            $table->string('source_file')->nullable();
            $table->string('sheet');
            $table->string('name');
            $table->string('variant', 40)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('kind', 12);
            $table->boolean('active')->default(true);
            $table->decimal('yield_qty', 14, 4)->nullable();
            $table->string('yield_unit', 20)->nullable();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->json('menu_options')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'outlet_id', 'source_key']);
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name');
            $table->decimal('qty', 14, 4)->nullable();
            $table->string('unit', 30)->nullable();
            $table->string('section', 60)->nullable();
            $table->string('note', 200)->nullable();
        });

        Schema::create('recipe_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name_key', 160);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipe_key', 160)->nullable();
            $table->boolean('ignored')->default(false);
            $table->decimal('factor', 14, 6)->nullable();
            $table->string('factor_unit', 20)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'name_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_ingredients');
        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('recipes');
    }
};
