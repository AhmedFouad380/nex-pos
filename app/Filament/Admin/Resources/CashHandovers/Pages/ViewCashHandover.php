<?php

namespace App\Filament\Admin\Resources\CashHandovers\Pages;

use App\Domain\CashManagement\Actions\ReceiveBranchCash;
use App\Domain\CashManagement\Models\CashHandover;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Filament\Actions\ActivityHistoryAction;
use App\Filament\Admin\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Support\DomainGuard;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/** محضر استلام نقدية: who took how much from which drawer, and the shifts it covered with their shortages. */
class ViewCashHandover extends Page
{
    use InteractsWithRecord;

    protected static string $resource = CashHandoverResource::class;

    protected string $view = 'filament.admin.cash-handover';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(CashHandoverResource::canView($this->record), 403);
    }

    public function handover(): CashHandover
    {
        $record = $this->getRecord();

        return $record instanceof CashHandover ? $record->loadMissing(['location', 'receiver', 'toAccount', 'transfer', 'fromSession.user'])
            : throw new \LogicException('Expected a cash receipt.');
    }

    public function getTitle(): string
    {
        return __('Cash receipt').' #'.$this->handover()->id.' — '.$this->handover()->location->name;
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        $summary = app(CashSessionSummary::class);

        return CashSession::query()->where('cash_handover_id', $this->handover()->id)->with('user')->orderBy('closed_at')->get()
            ->map(function (CashSession $s) use ($summary) {
                $sum = $summary->summarize($s);

                return ['session' => $s, 'cashier' => $s->user->name ?? '—', 'opening' => (float) $sum['opening'],
                    'in' => (float) $sum['cash_in_payments'] + (float) $sum['cash_in'],
                    'out' => (float) $sum['cash_out_payments'] + (float) $sum['cash_out'] + (float) $sum['handed_over'],
                    'expected' => (float) $s->expected_cash, 'counted' => (float) $s->counted_cash, 'difference' => (float) $s->difference,
                    'found' => $s->found_cash !== null ? (float) $s->found_cash : null];
            })->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')->color('gray')->alpineClickHandler('window.print()'),
            Action::make('cancel')->label(__('Cancel the receipt'))->icon('heroicon-o-arrow-uturn-left')->color('danger')
                ->visible(fn () => $this->handover()->voided_at === null && auth()->user()?->can('cash_register.close_others'))
                ->requiresConfirmation()->modalDescription(__('The transfer is voided and the shifts wait for their receipt again.'))
                ->action(function () {
                    DomainGuard::run(fn () => app(ReceiveBranchCash::class)->cancel($this->handover()));
                    Notification::make()->success()->title(__('Receipt cancelled'))->send();
                    $this->record = $this->resolveRecord($this->handover()->getKey());
                }),
            ActivityHistoryAction::make(),
        ];
    }
}
