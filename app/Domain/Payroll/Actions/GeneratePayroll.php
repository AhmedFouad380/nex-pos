<?php

namespace App\Domain\Payroll\Actions;

use App\Domain\CRM\Enums\ContactType;
use App\Domain\CRM\Models\Contact;
use App\Domain\Foundation\Services\DocumentNumberGenerator;
use App\Domain\Payroll\Enums\EmployeeStatus;
use App\Domain\Payroll\Enums\PayrollStatus;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\AdvanceBalances;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\PayrollTotals;
use App\Domain\Payroll\Services\SalarySplit;
use App\Domain\Shared\Enums\DocumentType;
use App\Support\Decimal;
use App\Support\DomainException;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Starts a month's payroll as a draft: one line per active employee of the branch (or of all branches)
 * that has no payroll for that month yet, with their salary, fixed allowances and this month's advance
 * installments filled in. Everything stays editable until it is approved.
 */
final class GeneratePayroll
{
    public function __construct(
        private readonly DocumentNumberGenerator $numbers,
        private readonly AdvanceBalances $advances,
        private readonly PayrollTotals $totals,
        private readonly SalarySplit $splits,
    ) {}

    /**
     * @param  ?list<int>  $contactIds  only these employees (default: everyone eligible)
     * @param  ?array<string, array<string, mixed>>  $lines  slot key ("contact-branch") => amounts as edited before saving; only these
     */
    public function handle(CarbonInterface $month, ?int $locationId = null, ?CarbonInterface $postingDate = null, ?string $note = null,
        ?array $contactIds = null, ?array $lines = null): PayrollRun
    {
        $period = CarbonImmutable::parse($month)->startOfMonth();

        return DB::transaction(function () use ($period, $locationId, $postingDate, $note, $contactIds, $lines) {
            $slots = $this->eligible($period, $locationId, $contactIds);
            if ($lines !== null) {
                $slots = $slots->filter(fn (array $slot) => array_key_exists($slot['key'], $lines))->values();
            }
            if ($slots->isEmpty()) {
                throw new DomainException(__('payroll.errors.no_employees'));
            }

            $run = PayrollRun::query()->create([
                'number' => $this->numbers->next(DocumentType::Payroll, $locationId),
                'period' => $period->toDateString(),
                // the month's last day — or today while the month is still running, so salaries paid early aren't dated after their payout
                'posting_date' => ($postingDate ? CarbonImmutable::parse($postingDate) : $period->endOfMonth()->min(today()))->toDateString(),
                'location_id' => $locationId,
                'status' => PayrollStatus::Draft,
                'note' => $note,
                'created_by' => auth()->id(),
            ]);

            $edited = [];
            foreach ($slots as $slot) {
                $line = $run->lines()->create($this->lineFor($slot['employee'], $period, $slot['location_id']));
                if ($lines !== null) {
                    $edited[$line->id] = $lines[$slot['key']];
                }
            }
            if ($lines !== null) { // same checks as editing a draft
                return app(UpdatePayrollLines::class)->handle($run, $edited);
            }

            return $this->totals->refresh($run);
        });
    }

    /**
     * The employee's line in a branch's payroll: on their own branch the salary less what other branches bear, with
     * the allowances and this month's advance installment; on a branch bearing a part of it, that part alone.
     *
     * @return array<string, mixed>
     */
    public function lineFor(Contact $employee, CarbonImmutable $period, ?int $locationId = null): array
    {
        $profile = $employee->employeeProfile;
        $locationId ??= $profile->location_id;
        $share = $this->splits->shareFor($employee, $locationId);
        $line = $share !== null
            ? ['contact_id' => $employee->id, 'location_id' => $locationId, 'base_salary' => Decimal::toDb($share), 'allowances' => Decimal::toDb(0)]
            : ['contact_id' => $employee->id, 'location_id' => $locationId,
                'base_salary' => Decimal::toDb($this->splits->homeSalary($employee)), 'allowances' => Decimal::toDb($profile->fixed_allowances ?? 0)];
        $earned = PayrollCalculator::earned($line);
        $line['advance_deduction'] = $share !== null ? Decimal::toDb(0) : Decimal::toDb(BigDecimal::max(Decimal::of(0),
            BigDecimal::min($earned, $this->advances->suggestedDeduction($employee, $period->endOfMonth()))));
        $line['earned'] = Decimal::toDb($earned);
        $line['net'] = Decimal::toDb(PayrollCalculator::net($line));

        return $line;
    }

    /**
     * Who goes on a payroll that month and on which branch: each active employee on their own branch, and on every
     * branch bearing a part of their salary — leaving out any already on a (live) payroll of that month there.
     *
     * @param  ?list<int>  $contactIds
     * @return Collection<int, array{employee: Contact, location_id: ?int, key: string}>
     */
    public function eligible(CarbonImmutable $period, ?int $locationId, ?array $contactIds = null): Collection
    {
        $taken = PayrollLine::query()->whereHas('run', fn (Builder $query) => $query->whereNull('voided_at')->whereDate('period', $period->toDateString()))
            ->get(['contact_id', 'location_id'])->mapWithKeys(fn (PayrollLine $line) => [self::slotKey($line->contact_id, $line->location_id) => true]);

        $employees = Contact::query()
            ->where('type', ContactType::Employee)->where('is_active', true)
            ->when($contactIds !== null, fn (Builder $query) => $query->whereIn('id', $contactIds))
            ->whereHas('employeeProfile', fn (Builder $query) => $query
                ->where('status', EmployeeStatus::Active)
                ->where(fn (Builder $q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $period->endOfMonth()->toDateString()))
                ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $period->toDateString())))
            ->with('employeeProfile.salarySplits')->orderBy('name')
            ->get();

        $slots = collect();
        foreach ($employees as $employee) {
            $home = $employee->employeeProfile->location_id;
            $branches = $locationId === null || $home === $locationId ? [$home] : [];
            foreach ($employee->employeeProfile->salarySplits as $split) {
                if ($split->location_id !== $home && ($locationId === null || $split->location_id === $locationId)
                    && Decimal::of($split->amount)->isPositive()) {
                    $branches[] = $split->location_id;
                }
            }
            foreach ($branches as $branch) {
                $key = self::slotKey($employee->id, $branch);
                if (! $taken->has($key)) {
                    $slots->push(['employee' => $employee, 'location_id' => $branch, 'key' => $key]);
                }
            }
        }

        return $slots;
    }

    public static function slotKey(int $contactId, ?int $locationId): string
    {
        return $contactId.'-'.($locationId ?? 0);
    }
}
