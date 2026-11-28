<?php

namespace App\Filament\Admin\Resources\CashHandovers\Pages;

use App\Domain\CashManagement\Models\CashSession;
use App\Filament\Admin\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Support\UserLocations;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;

class ListCashHandovers extends ListRecords
{
    protected static string $resource = CashHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('receive')->label(__('Receive branch cash'))->icon('heroicon-o-inbox-arrow-down')->color('success')
                ->visible(fn () => (bool) auth()->user()?->can('cash_register.close_others'))
                ->schema([Select::make('location')->label(__('Location'))->required()->options(fn () => self::branchOptions())])
                ->action(fn (array $data) => $this->redirect(CashHandoverResource::getUrl('receive', ['location' => $data['location']]))),
        ];
    }

    /** @return array<int, string> branches, with how many shifts wait for their receipt */
    public static function branchOptions(): array
    {
        return collect(UserLocations::options())->map(function (string $name, int $id) {
            $waiting = CashSession::query()->awaitingReceipt()->whereHas('cashRegister', fn ($q) => $q->where('location_id', $id))->count();

            return $waiting ? $name.' — '.__('Shifts awaiting receipt: :count', ['count' => $waiting]) : $name;
        })->all();
    }
}
