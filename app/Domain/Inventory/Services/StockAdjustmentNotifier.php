<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Inventory\Models\StockAdjustment;
use App\Domain\Inventory\Models\StockAdjustmentItem;
use App\Models\User;
use App\Support\BellNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * After a stock adjustment (found stock, loss, damage, expiry, or a count posted): tells the managers of the branch
 * who may void it what changed, by whom, its value and why — the person who made it is never among them.
 */
final class StockAdjustmentNotifier
{
    public function created(StockAdjustment $adjustment): void
    {
        $adjustment->loadMissing(['location', 'creator', 'items.variation.product', 'items.unit']);
        $lines = $adjustment->items->take(5)->map(fn (StockAdjustmentItem $item) => rtrim(rtrim(number_format(abs((float) $item->qty), 3), '0'), '.')
            .' '.($item->unit->name ?? '').' '.$item->variation->fullName())->implode('، ');
        if ($adjustment->items->count() > 5) {
            $lines .= ' '.__('inventory.adjusted.more', ['count' => $adjustment->items->count() - 5]);
        }

        $notification = Notification::make()
            ->title(__('inventory.adjusted.title', ['type' => $adjustment->type->getLabel(), 'branch' => $adjustment->location->name ?? '—',
                'user' => $adjustment->creator->name ?? '—']))
            ->body(__('inventory.adjusted.body', ['items' => $lines, 'value' => number_format(abs((float) $adjustment->total_cost), 2),
                'reason' => $adjustment->reason ?: '—']))
            ->icon('heroicon-o-adjustments-horizontal')->iconColor($adjustment->type->value === 'increase' || $adjustment->type->value === 'opening' ? 'info' : 'warning')
            ->actions([Action::make('open')->label(__('inventory.adjusted.open'))
                ->url(route('filament.admin.resources.stock-adjustments.view', ['record' => $adjustment]))->markAsRead()]);

        $locationId = $adjustment->location_id;
        BellNotification::send($notification, User::query()->active()->whereKeyNot($adjustment->created_by ?? 0)->get()
            ->filter(fn (User $user) => $user->can('stock_adjustments.void') && $user->accessibleLocations()->whereKey($locationId)->exists()));
    }
}
