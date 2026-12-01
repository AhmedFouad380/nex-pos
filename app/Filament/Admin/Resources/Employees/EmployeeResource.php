<?php

namespace App\Filament\Admin\Resources\Employees;

use App\Domain\CRM\Enums\ContactType;
use App\Domain\CRM\Models\Contact;
use App\Domain\Payroll\Enums\EmployeeStatus;
use App\Domain\Payroll\Services\AdvanceBalances;
use App\Domain\Payroll\Services\AdvanceLimit;
use App\Filament\Admin\Support\ContactResource;
use App\Filament\NavigationGroup;
use App\Filament\Support\UserLocations;
use App\Models\User;
use App\Settings\PayrollSettings;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class EmployeeResource extends ContactResource
{
    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Payroll;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?int $navigationSort = 1;

    public static function side(): ContactType
    {
        return ContactType::Employee;
    }

    public static function getModelLabel(): string
    {
        return __('Employee');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Employees');
    }

    protected static function extraFormComponents(): array
    {
        return [
            Section::make(__('Salary data'))->columnSpanFull()->columns(3)->relationship('employeeProfile')->schema([
                TextInput::make('job_title')->label(__('Job title'))->maxLength(255),
                Select::make('location_id')->label(__('Location'))->options(fn () => UserLocations::options())
                    ->helperText(__('A branch payroll includes only its own employees.')),
                Select::make('user_id')->label(__('System user'))->searchable()
                    ->options(fn () => User::query()->orderBy('name')->pluck('name', 'id'))
                    ->unique('employee_profiles', 'user_id', ignoreRecord: true)
                    ->helperText(__('The account this employee signs in with — needed to request advances.')),
                Select::make('status')->label(__('Status'))->options(EmployeeStatus::class)->default(EmployeeStatus::Active)->required(),
                TextInput::make('base_salary')->label(__('Monthly salary'))->numeric()->minValue(0)->default(0)->required(),
                TextInput::make('fixed_allowances')->label(__('Fixed monthly allowances'))->numeric()->minValue(0)->default(0)
                    ->helperText(__('Transport, meals… added to every payroll.')),
                TextInput::make('advance_limit_percent')->label(__('Monthly advance limit %'))->numeric()->minValue(0)->maxValue(100)->suffix('%')
                    ->helperText(fn () => __('Of the base salary. Leave empty for the general limit (:percent%).',
                        ['percent' => rtrim(rtrim(number_format((float) app(PayrollSettings::class)->advance_limit_percent, 2), '0'), '.')])),
                DatePicker::make('hire_date')->label(__('Hire date')),
                DatePicker::make('end_date')->label(__('End date')),
                TextInput::make('national_id')->label(__('National ID'))->maxLength(30),
                TextInput::make('bank_account')->label(__('Bank account'))->maxLength(60),
                Textarea::make('notes')->label(__('Notes'))->rows(2)->columnSpanFull(),
                self::salarySplitsField(),
            ]),
        ];
    }

    /** توزيع الراتب على الفروع: fixed amounts other branches bear; the rest stays on the employee's own branch. */
    private static function salarySplitsField(): Repeater
    {
        $total = fn (Get $get) => collect($get('salarySplits') ?? [])->sum(fn ($row) => (float) ($row['amount'] ?? 0));

        return Repeater::make('salarySplits')->relationship()->label(__('Salary split over branches'))->columnSpanFull()
            ->addActionLabel(__('Add a branch'))->reorderable(false)->defaultItems(0)->live()
            ->table([TableColumn::make(__('Location')), TableColumn::make(__('Amount'))->width('220px')])
            ->schema([
                Select::make('location_id')->options(fn () => UserLocations::options())->required()->distinct()
                    ->disableOptionWhen(fn (string $value, Get $get) => (int) $value === (int) $get('../../location_id')),
                TextInput::make('amount')->numeric()->minValue(0.01)->required()->live(onBlur: true),
            ])
            ->helperText(function (Get $get) use ($total) {
                $salary = (float) $get('base_salary');
                $parts = $total($get);
                if ($parts <= 0) {
                    return __('Leave it empty when the whole salary is on the branch of the employee.');
                }

                return __('On other branches: :parts — on the branch of the employee: :rest (with every addition and deduction).',
                    ['parts' => number_format($parts, 2), 'rest' => number_format($salary - $parts, 2)]);
            })
            ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get, $total) {
                if ($total($get) > (float) $get('base_salary')) {
                    $fail(__('payroll.errors.split_exceeds_salary', ['parts' => number_format($total($get), 2),
                        'salary' => number_format((float) $get('base_salary'), 2)]));
                }
            });
    }

    protected static function extraInfolistComponents(): array
    {
        return [
            Section::make(__('Salary data'))->columnSpanFull()->columns(4)->schema([
                TextEntry::make('employeeProfile.job_title')->label(__('Job title'))->placeholder('—'),
                TextEntry::make('employeeProfile.location.name')->label(__('Location'))->placeholder('—'),
                TextEntry::make('employeeProfile.status')->label(__('Status'))->badge()->placeholder(__('No salary data yet')),
                TextEntry::make('employeeProfile.hire_date')->label(__('Hire date'))->date()->placeholder('—'),
                TextEntry::make('employeeProfile.base_salary')->label(__('Monthly salary'))->numeric(2)->placeholder('—'),
                TextEntry::make('employeeProfile.fixed_allowances')->label(__('Fixed monthly allowances'))->numeric(2)->placeholder('—'),
                TextEntry::make('advance_limit')->label(__('Advances this month'))
                    ->state(function (Contact $record) {
                        $f = app(AdvanceLimit::class)->for($record, now());

                        return $f['limit'] === null ? __('Salary not set: no advances')
                            : __(':taken of :limit (available :available)', ['taken' => number_format((float) (string) $f['taken'], 2),
                                'limit' => number_format((float) (string) $f['limit'], 2), 'available' => number_format((float) (string) $f['available'], 2)]);
                    }),
                TextEntry::make('open_advances')->label(__('Open advances'))
                    ->state(fn (Contact $record) => (string) app(AdvanceBalances::class)->openTotal($record))->numeric(2)
                    ->color(fn ($state) => (float) $state > 0 ? 'warning' : null),
                TextEntry::make('employeeProfile.national_id')->label(__('National ID'))->placeholder('—'),
                TextEntry::make('salary_split')->label(__('Salary split over branches'))->columnSpanFull()->listWithLineBreaks()
                    ->state(fn (Contact $record) => $record->employeeProfile?->salarySplits()->with('location')->get()
                        ->map(fn ($split) => $split->location->name.': '.number_format((float) $split->amount, 2))->all() ?: null)
                    ->placeholder(__('All on the branch of the employee')),
            ]),
        ];
    }

    protected static function extraTableColumns(): array
    {
        return [
            TextColumn::make('employeeProfile.job_title')->label(__('Job title'))->placeholder('—')->toggleable(),
            TextColumn::make('employeeProfile.location.name')->label(__('Location'))->placeholder('—')->toggleable(),
            TextColumn::make('employeeProfile.base_salary')->label(__('Monthly salary'))->numeric(2)->placeholder('—'),
            TextColumn::make('employeeProfile.status')->label(__('Status'))->badge()->placeholder(__('No salary data yet')),
        ];
    }

    protected static function extraTableFilters(): array
    {
        return [
            SelectFilter::make('location')->label(__('Location'))->multiple()->options(fn () => UserLocations::options())
                ->query(fn (Builder $query, array $data) => $query->when($data['values'] ?? [], fn (Builder $query, array $ids) => $query
                    ->whereHas('employeeProfile', fn (Builder $profile) => $profile->whereIn('location_id', $ids)))),
        ];
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\PaymentsRelationManager::class,
            RelationManagers\AdvancesRelationManager::class,
            RelationManagers\PayrollLinesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployees::route('/'),
            'create' => Pages\CreateEmployee::route('/create'),
            'view' => Pages\ViewEmployee::route('/{record}'),
            'edit' => Pages\EditEmployee::route('/{record}/edit'),
            'statement' => Pages\EmployeeStatement::route('/{record}/statement'),
        ];
    }
}
