<?php

namespace App\Filament\Admin\Resources\Purchases\Schemas;

use App\Domain\Catalog\Actions\SaveProduct;
use App\Domain\Catalog\Enums\BarcodeType;
use App\Domain\Catalog\Enums\ProductType;
use App\Domain\Catalog\Enums\TaxType;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Unit;
use App\Domain\Catalog\Models\VariationBarcode;
use App\Domain\Foundation\Models\Location;
use App\Settings\InventorySettings;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

/**
 * A new item from the purchase line itself: the few things a purchase needs (name, unit, prices, barcode); the rest
 * takes the product page's defaults — a single item, stock tracked, for sale at every active branch.
 */
final class QuickProduct
{
    /** @return array<int, Grid> */
    public static function form(): array
    {
        $inventory = app(InventorySettings::class);

        return [
            Grid::make(2)->schema([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->columnSpanFull(),
                TextInput::make('sku')->label(__('SKU'))->maxLength(60)->unique('products', 'sku')
                    ->helperText(__('Leave empty to generate automatically.')),
                Select::make('category_id')->label(__('Category'))->searchable()->visible($inventory->enable_categories)
                    ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id')),
                Select::make('unit_id')->label(__('Unit'))->required()->default($inventory->default_unit_id)
                    ->options(fn () => Unit::query()->whereNull('base_unit_id')->pluck('name', 'id')),
                TextInput::make('purchase_price')->label(__('Purchase price (excl. tax)'))->numeric()->minValue(0)->default(0),
                TextInput::make('sell_price')->label(__('Selling price'))->numeric()->minValue(0)->required(),
                TagsInput::make('barcodes')->label(__('Barcodes'))->placeholder(__('Scan or type, then Enter'))->columnSpanFull()
                    ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                        $taken = VariationBarcode::query()->whereIn('barcode', array_map('trim', (array) $value))->with('variation.product')->first();
                        if ($taken) {
                            $fail(__('catalog.errors.barcode_taken', ['barcode' => $taken->barcode, 'item' => $taken->variation->fullName()]));
                        }
                    }),
            ]),
        ];
    }

    /** Saves the item and gives back its variation, for the purchase line. */
    public static function create(array $data): int
    {
        $product = app(SaveProduct::class)->handle([
            ...$data,
            'type' => ProductType::Single,
            'tax_type' => TaxType::Inclusive,
            'barcode_type' => BarcodeType::C128,
            'track_stock' => true,
            'is_active' => true,
            'is_sellable' => true,
            'location_ids' => Location::query()->where('is_active', true)->pluck('id')->all(),
        ]);

        return $product->variations()->value('id');
    }
}
