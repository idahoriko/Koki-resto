<?php

namespace App\Recipes;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeIngredient;

/**
 * HPP per recipe from the Odoo cost of each ingredient (App\Models\Product, synced from Odoo): an outlet's recipes at
 * the cost of the outlet's Odoo company, the central kitchen's (no outlet) at head office cost (unit_cost).
 */
class RecipeCosting
{
    public function book(?Outlet $outlet): RecipeBook
    {
        return new RecipeBook(
            $outlet,
            Recipe::with(['lines', 'menuItem'])->where('outlet_id', $outlet?->id)->orderBy('id')->get(),
            RecipeIngredient::with('product')->get()->keyBy('name_key'),
            Product::where('active', true)->orderBy('id')->get(),
        );
    }
}
