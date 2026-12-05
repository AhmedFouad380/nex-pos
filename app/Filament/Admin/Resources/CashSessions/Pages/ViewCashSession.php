<?php

namespace App\Filament\Admin\Resources\CashSessions\Pages;

use App\Domain\CashManagement\Actions\AddShiftOperation;
use App\Domain\CashManagement\Actions\CloseCashSession;
use App\Domain\CashManagement\Actions\EditShiftAmounts;
use App\Domain\CashManagement\Enums\CashSessionStatus;
use App\Domain\CashManagement\Models\CashSession;
use App\Domain\CashManagement\Services\CashSessionSummary;
use App\Domain\CRM\Enums\ContactType;
use App\Domain\CRM\Models\Contact;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Models\Payment;
use App\Filament\Actions\ActivityHistoryAction;
use App\Filament\Admin\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Admin\Resources\CashSessions\CashSessionResource;
use App\Filament\Support\AccountOptions;
use App\Filament\Support\DomainGuard;
use App\Support\DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** X report while open, Z report once closed. A manager can close someone else's shift. */
class ViewCashSession extends Page
{
    use InteractsWithRecord;

    protected static string $resource = CashSessionResource::class;

    protected string $view = 'filament.admin.cash-session';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(CashSessionResource::canView($this->record), 403);
    }

    public function getTitle(): string
    {
        return __('Shift').' — '.$this->session()->user->name;
    }

    public function session(): CashSession
    {
        $record = $this->getRecord();

        return $record instanceof CashSession ? $record->loadMissing(['cashRegister.location', 'user', 'closer', 'movements.creator', 'handover.receiver', 'handover.toAccount', 'previous.user'])
            : throw new \LogicException('Expected a cash session.');
    }

    public function summary(): array
    {
        return app(CashSessionSummary::class)->summarize($this->session());
    }

    /** @return list<array{payment: Payment, kind: string}> */
    public function operations(): array
    {
        return app(CashSessionSummary::class)->operations($this->session());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')->label(__('Print'))->icon('heroicon-o-printer')->color('gray')->alpineClickHandler('window.print()'),
            Action::make('close')->label(__('Close shift'))->icon('heroicon-o-lock-closed')->color('danger')
                ->visible(fn () => $this->session()->status === CashSessionStatus::Open
                    && (auth()->user()?->can('cash_register.close_others') || ($this->session()->user_id === auth()->id() && auth()->user()?->can('cash_register.close'))))
                ->schema([
                    TextInput::make('counted')->label(__('Counted cash'))->numeric()->minValue(0)->required()
                        ->default(fn () => (float) $this->summary()['expected_cash']),
                    TextInput::make('card_slips')->label(__('Card slips'))->numeric()->integer()->minValue(0)->default(0),
                    Textarea::make('note')->label(__('Note'))->rows(2),
                ])
                ->action(function (array $data) {
                    try {
                        app(CloseCashSession::class)->handle($this->session(), $data['counted'], [], (int) $data['card_slips'], note: $data['note'] ?? null);
                        Notification::make()->success()->title(__('Shift closed'))->send();
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                    }
                    $this->record = $this->resolveRecord($this->session()->getKey());
                }),
            Action::make('editAmounts')->label(__('Edit amounts'))->icon('heroicon-o-pencil-square')->color('warning')
                ->visible(fn () => $this->session()->cash_handover_id === null && auth()->user()?->can('cash_register.close_others'))
                ->modalDescription(__('Correct the opening cash of this shift, and the counted cash once it is closed. The expected cash is recalculated from the opening cash and the shift operations, with the shortage / overage and its entry; the change is kept in the activity log with your name.'))
                ->fillForm(fn () => ['opening_float' => (float) $this->session()->opening_float, 'expected' => (float) $this->session()->expected_cash,
                    'counted' => (float) $this->session()->counted_cash])
                ->schema([
                    TextInput::make('opening_float')->label(__('Opening cash'))->numeric()->minValue(0)->required()->live(onBlur: true)
                        // the expected follows: what the operations brought + the new opening cash
                        ->afterStateUpdated(fn ($state, Set $set) => $set('expected', round((float) $this->summary()['expected_cash'] - (float) $this->session()->opening_float + (float) $state, 2))),
                    TextInput::make('expected')->label(__('Expected in drawer'))->numeric()->required()
                        ->helperText(fn () => __('Calculated from the shift operations').': '.number_format((float) $this->summary()['expected_cash'], 2))
                        ->visible(fn () => $this->session()->status === CashSessionStatus::Closed),
                    TextInput::make('counted')->label(__('Counted cash'))->numeric()->minValue(0)->required()
                        ->visible(fn () => $this->session()->status === CashSessionStatus::Closed),
                    Textarea::make('reason')->label(__('Reason'))->rows(2)->required(),
                ])
                ->action(function (array $data) {
                    DomainGuard::run(fn () => app(EditShiftAmounts::class)->handle($this->session(), $data['opening_float'], $data['counted'] ?? null, $data['reason'], $data['expected'] ?? null));
                    Notification::make()->success()->title(__('Shift amounts updated'))->send();
                    $this->record = $this->resolveRecord($this->session()->getKey());
                }),
            Action::make('addOperation')->label(__('Add an operation'))->icon('heroicon-o-plus-circle')->color('gray')
                ->visible(fn () => $this->session()->cash_handover_id === null && auth()->user()?->can('cash_register.close_others'))
                ->modalDescription(__('Record a cash operation someone forgot on this shift, from the branch box. On a closed shift the expected cash and the shortage / overage are recalculated.'))
                ->schema([
                    ToggleButtons::make('kind')->label(__('Type'))->inline()->required()->live()->default('payment')
                        ->options(collect(AddShiftOperation::KINDS)->mapWithKeys(fn (string $k) => [$k => __('cash.operation_kinds.'.$k)])->all())
                        ->afterStateUpdated(fn (Set $set) => $set('contact_id', null)),
                    ToggleButtons::make('party')->label(__('Party'))->inline()->live()->default('supplier')
                        ->options(fn (Get $get) => ['supplier' => __('Supplier'), 'customer' => __('Customer'), 'employee' => __('Employee'),
                            ...($get('kind') === 'payment' ? ['account' => __('Account')] : [])])
                        ->visible(fn (Get $get) => in_array($get('kind'), ['payment', 'receipt'], true))
                        ->afterStateUpdated(fn (Set $set) => $set('contact_id', null)),
                    Select::make('contact_id')->label(fn (Get $get) => $get('kind') === 'advance' ? __('Employee') : __('Name'))->searchable()
                        ->required(fn (Get $get) => $get('kind') === 'advance' || (in_array($get('kind'), ['payment', 'receipt'], true) && $get('party') !== 'account'))
                        ->visible(fn (Get $get) => $get('kind') === 'advance' || (in_array($get('kind'), ['payment', 'receipt'], true) && $get('party') !== 'account'))
                        // the first 50 listed, the rest found by searching (name, mobile or code)
                        ->options(fn (Get $get) => self::contacts($get)->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getSearchResultsUsing(fn (Get $get, string $search) => self::contacts($get)
                            ->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                            ->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn (Get $get, $value) => self::contacts($get)->whereKey($value)->value('name')),
                    Select::make('counter_account_id')->label(__('Paid for (account)'))->searchable()->options(fn () => AccountOptions::manual())
                        ->required(fn (Get $get) => $get('kind') === 'payment' && $get('party') === 'account')
                        ->visible(fn (Get $get) => $get('kind') === 'payment' && $get('party') === 'account'),
                    Select::make('expense_category_id')->label(__('Expense category'))->searchable()
                        ->options(fn () => ExpenseCategory::query()->orderBy('name')->pluck('name', 'id'))
                        ->visible(fn (Get $get) => $get('kind') === 'expense'),
                    TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required(),
                    DateTimePicker::make('at')->label(__('Date'))->required()
                        ->default(fn () => $this->session()->closed_at ?? now()),
                    Textarea::make('note')->label(__('Note'))->rows(2),
                ])
                ->action(function (array $data) {
                    DomainGuard::run(fn () => app(AddShiftOperation::class)->handle($this->session(), $data['kind'], [
                        'amount' => $data['amount'],
                        'contact_id' => filled($data['contact_id'] ?? null) ? (int) $data['contact_id'] : null,
                        'counter_account_id' => filled($data['counter_account_id'] ?? null) ? (int) $data['counter_account_id'] : null,
                        'expense_category_id' => filled($data['expense_category_id'] ?? null) ? (int) $data['expense_category_id'] : null,
                        'at' => Carbon::parse($data['at']),
                        'note' => $data['note'] ?? null,
                    ]));
                    Notification::make()->success()->title(__('Operation added to the shift'))->send();
                    $this->record = $this->resolveRecord($this->session()->getKey());
                }),
            Action::make('receive')->label(__('Receive branch cash'))->icon('heroicon-o-inbox-arrow-down')->color('success')
                ->visible(fn () => ($this->session()->awaitsReceipt() || $this->session()->status === CashSessionStatus::Open)
                    && auth()->user()?->can('cash_register.close_others'))
                ->url(fn () => CashHandoverResource::getUrl('receive', ['location' => $this->session()->cashRegister->location_id])),
            ActivityHistoryAction::make(),
        ];
    }

    /** Who the shift operation can be with: employees for an advance, else the chosen party's active contacts. */
    private static function contacts(Get $get): Builder
    {
        return Contact::query()->where('is_active', true)->whereIn('type', match (true) {
            $get('kind') === 'advance', $get('party') === 'employee' => [ContactType::Employee],
            $get('party') === 'customer' => [ContactType::Customer, ContactType::Both],
            default => [ContactType::Supplier, ContactType::Both],
        });
    }
}
