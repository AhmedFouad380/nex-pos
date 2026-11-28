<?php

namespace App\Filament\Admin\Resources\CashHandovers;

use App\Domain\CashManagement\Models\CashHandover;
use App\Filament\Admin\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Admin\Resources\CashHandovers\Pages\ReceiveBranchCash;
use App\Filament\Admin\Resources\CashHandovers\Pages\ViewCashHandover;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\NavigationGroup;
use App\Filament\Support\UserLocations;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** استلامات النقدية: each time a manager / the accountant took the cash of a branch drawer, with the shifts it covered. */
class CashHandoverResource extends Resource
{
    use AuthorizesWithPermissions;

    protected static ?string $model = CashHandover::class;

    protected static ?string $slug = 'cash-handovers';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroup::CashManagement;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('Cash receipt');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Cash receipts');
    }

    protected static function permissionFor(string $action): string|false
    {
        return match ($action) {
            'viewAny', 'view' => 'cash_register.view',
            'create' => 'cash_register.close_others',
            default => false,
        };
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        return $user instanceof User && ! $user->isSuperAdmin() && ! $user->can('locations.access_all')
            ? $query->whereIn('location_id', array_keys(UserLocations::options()))
            : $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['location', 'receiver', 'toAccount'])->withCount('sessions'))
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('id')->label(__('Number'))->prefix('#')->weight('bold')
                    ->description(fn (CashHandover $r) => $r->voided_at ? __('Voided') : null),
                TextColumn::make('received_at')->label(__('Date'))->dateTime()->sortable(),
                TextColumn::make('location.name')->label(__('Location')),
                TextColumn::make('sessions_count')->label(__('Shifts')),
                TextColumn::make('drawer_cash')->label(__('In the drawer'))->numeric(2),
                TextColumn::make('amount')->label(__('Amount received'))->numeric(2)->weight('bold'),
                TextColumn::make('kept_float')->label(__('Float left in the drawer'))->numeric(2)->toggleable(),
                TextColumn::make('toAccount.name')->label(__('Into box'))->placeholder('—'),
                TextColumn::make('receiver.name')->label(__('Received by')),
            ])
            ->filters([
                SelectFilter::make('location_id')->label(__('Location'))->options(fn () => UserLocations::options()),
                Filter::make('hide_voided')->label(__('Hide voided'))->default()->query(fn (Builder $query) => $query->whereNull('voided_at')),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashHandovers::route('/'),
            'receive' => ReceiveBranchCash::route('/receive/{location}'),
            'view' => ViewCashHandover::route('/{record}'),
        ];
    }
}
