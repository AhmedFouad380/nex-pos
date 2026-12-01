<?php

use App\Domain\Finance\Actions\RecordJournalEntry;
use App\Domain\Finance\Enums\AccountType;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\JournalLine;
use App\Domain\Foundation\Models\Location;
use App\Domain\Payroll\Actions\ApprovePayroll;
use App\Domain\Payroll\Actions\GeneratePayroll;
use App\Domain\Reporting\Services\FinancialStatements;
use App\Filament\Admin\Pages\Reports\BalanceSheetPage;
use App\Filament\Admin\Pages\Reports\ProfitAndLossPage;
use App\Filament\Admin\Pages\TrialBalance;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

/** قائمة الدخل، الميزانية وميزان المراجعة لفرع: only the journal lines of that branch. */
beforeEach(function () {
    seedBaseData();
    $this->actingAs(User::query()->firstOrFail());
    Filament::setCurrentPanel('admin');
    $this->a = Location::query()->firstOrFail();
    $this->b = Location::query()->create(['name' => 'فرع الزلزال', 'code' => 'ZL']);
    $cash = Account::query()->where('sub_type', 'cash')->where('is_postable', true)->value('id');
    $income = Account::query()->where('type', AccountType::Income)->where('sub_type', 'other_income')->value('id');
    $rent = Account::query()->where('type', AccountType::Expense)->where('is_postable', true)->whereNull('sub_type')->value('id');
    $entry = fn (int $location, int $debit, int $credit, int $amount) => app(RecordJournalEntry::class)->handle(now(), 'اختبار',
        [['account_id' => $debit, 'debit' => $amount], ['account_id' => $credit, 'credit' => $amount]], $location);
    $entry($this->a->id, $cash, $income, 1000); // branch A earns 1000
    $entry($this->b->id, $cash, $income, 300);  // branch B earns 300
    $entry($this->b->id, $rent, $cash, 500);    // and spends 500
});

it('gives each branch its own income statement, balance sheet and trial balance', function () {
    $statements = app(FinancialStatements::class);
    $from = now()->startOfMonth();
    expect($statements->incomeStatement($from, now())['net_profit'])->toBe('800.00')
        ->and($statements->incomeStatement($from, now(), [$this->a->id])['net_profit'])->toBe('1000.00')
        ->and($statements->incomeStatement($from, now(), [$this->b->id])['net_profit'])->toBe('-200.00')
        ->and($statements->balanceSheet(now(), [$this->b->id])['balanced'])->toBeTrue();

    livewire(ProfitAndLossPage::class)->set('location', (string) $this->b->id)->assertOk()->assertSee('-200.00');
    livewire(BalanceSheetPage::class)->set('location', (string) $this->b->id)->assertOk();
    livewire(TrialBalance::class)->set('location', (string) $this->b->id)->assertOk()->assertSee('فرع الزلزال');
});

it('puts each share of a split salary on its branch in the salaries entry', function () {
    $employee = makeEmployee('5000');
    $employee->employeeProfile->salarySplits()->create(['location_id' => $this->b->id, 'amount' => 2000]);
    foreach ([$this->a->id, $this->b->id] as $location) {
        app(ApprovePayroll::class)->handle(app(GeneratePayroll::class)->handle(now(), $location));
    }
    $salaries = Account::query()->where('sub_type', 'salaries')->value('id');
    expect(JournalLine::query()->where('account_id', $salaries)->get()->groupBy('location_id')->map->sum('debit')->map(fn ($v) => (float) $v)->all())
        ->toEqual([$this->a->id => 3000.0, $this->b->id => 2000.0]);
});
