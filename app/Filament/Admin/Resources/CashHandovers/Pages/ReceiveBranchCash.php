<?php

namespace App\Filament\Admin\Resources\CashHandovers\Pages;

use App\Domain\CashManagement\Actions\ReceiveBranchCash as ReceiveBranchCashAction;
use App\Domain\CashManagement\Models\CashHandover;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\BranchCash;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\Foundation\Models\Location;
use App\Filament\Admin\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Support\AccountOptions;
use App\Filament\Support\DomainGuard;
use App\Filament\Support\UserLocations;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Collection;

/** استلام ورديات الفرع: the closed shifts of a branch since the last receipt, their totals and shortages, and the receipt itself. */
class ReceiveBranchCash extends Page
{
    protected static string $resource = CashHandoverResource::class;

    protected string $view = 'filament.admin.receive-branch-cash';

    public int $location;

    public function mount(int|string $location): void
    {
        abort_unless(auth()->user()?->can('cash_register.close_others') && array_key_exists((int) $location, UserLocations::options()), 403);
        $this->location = (int) $location;
    }

    public function getTitle(): string
    {
        return __('Receive branch cash').' — '.Location::query()->whereKey($this->location)->value('name');
    }

    public function openShift(): ?CashSession
    {
        return app(BranchCash::class)->openShift($this->location);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, in: float, out: float, shortage: float, overage: float,
     *     by_cashier: array<string, float>, drawer: float, open: ?array<string, mixed>}
     */
    public function overview(): array
    {
        $summary = app(CashSessionSummary::class);
        $row = function (CashSession $s) use ($summary) {
            $sum = $summary->summarize($s);
            $closed = $s->status->value === 'closed';

            return [
                'session' => $s, 'cashier' => $s->user->name ?? '—',
                'opening' => (float) $sum['opening'],
                'in' => (float) $sum['cash_in_payments'] + (float) $sum['cash_in'],
                'out' => (float) $sum['cash_out_payments'] + (float) $sum['cash_out'] + (float) $sum['handed_over'],
                'expected' => $closed ? (float) $s->expected_cash : (float) $sum['expected_cash'],
                'counted' => $closed ? (float) $s->counted_cash : null,
                'difference' => $closed ? (float) $s->difference : null,
                'found' => $s->found_cash !== null ? (float) $s->found_cash : null,
            ];
        };
        $rows = app(ReceiveBranchCashAction::class)->pending($this->location)->map($row)->all();
        $open = ($shift = $this->openShift()) ? $row($shift) : null;

        $all = collect($rows)->when($open, fn (Collection $c) => $c->push($open));
        $byCashier = collect($rows)->filter(fn ($r) => $r['difference'] < 0)->groupBy('cashier')->map(fn ($g) => (float) $g->sum('difference'))->all();

        return [
            'rows' => $rows, 'open' => $open,
            'in' => (float) $all->sum('in'), 'out' => (float) $all->sum('out'),
            'shortage' => (float) collect($rows)->filter(fn ($r) => $r['difference'] < 0)->sum('difference'),
            'overage' => (float) collect($rows)->filter(fn ($r) => $r['difference'] > 0)->sum('difference'),
            'by_cashier' => $byCashier,
            'drawer' => (float) (string) app(BranchCash::class)->drawerNow($this->location),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('receive')->label(__('Receive the cash'))->icon('heroicon-o-inbox-arrow-down')->color('success')
                ->modalDescription(fn () => $this->openShift()
                    ? __('A shift is open: the amount comes out of its drawer and the shift goes on with the rest.')
                    : __('The amount moves from the branch box to the box you choose; the float stays in the drawer for the next shift.'))
                ->fillForm(fn () => ['amount' => $this->overview()['drawer'], 'kept_float' => 0,
                    // into the branch's خزنة when it has one, else where this user received last time
                    'to_account_id' => app(BranchCash::class)->safeFor($this->location)
                        ?? CashHandover::query()->where('received_by', auth()->id())->whereNotNull('to_account_id')->latest('id')->value('to_account_id')])
                ->schema([
                    TextInput::make('amount')->label(__('Amount received'))->numeric()->minValue(0)->required()
                        ->helperText(fn () => __('In the drawer now').': '.number_format($this->overview()['drawer'], 2)),
                    TextInput::make('kept_float')->label(__('Float left in the drawer'))->numeric()->minValue(0)->default(0)
                        ->visible(fn () => $this->openShift() === null),
                    // every box, the branch's own drawer too — marked, since the cash is taken out of it
                    Select::make('to_account_id')->label(__('Into box'))->searchable()->required()
                        ->options(function () {
                            $drawer = app(BranchCash::class)->boxFor($this->location);

                            return collect(AccountOptions::usableMoney())->map(fn (array $group) => collect($group)
                                ->map(fn (string $name, int $id) => $id === $drawer ? $name.' — '.__('the drawer of this branch') : $name)->all())->all();
                        })
                        ->disableOptionWhen(fn (string $value) => (int) $value === app(BranchCash::class)->boxFor($this->location))
                        ->helperText(fn () => app(BranchCash::class)->safeFor($this->location) ? null
                            : __('This branch has no box of its own apart from the drawer: set one on the cash boxes page, and the cash comes into it by itself.')),
                    Textarea::make('note')->label(__('Note'))->rows(2),
                ])
                ->action(function (array $data) {
                    $handover = DomainGuard::run(fn () => app(ReceiveBranchCashAction::class)->handle($this->location, $data['amount'],
                        (int) $data['to_account_id'], $data['kept_float'] ?? 0, $data['note'] ?? null));
                    Notification::make()->success()->title(__('Branch cash received'))->send();
                    $this->redirect(CashHandoverResource::getUrl('view', ['record' => $handover]));
                }),
            Action::make('back')->label(__('Back'))->color('gray')->url(CashHandoverResource::getUrl()),
        ];
    }
}
