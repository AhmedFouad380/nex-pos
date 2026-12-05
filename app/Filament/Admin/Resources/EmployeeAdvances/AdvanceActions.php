<?php

namespace App\Filament\Admin\Resources\EmployeeAdvances;

use App\Domain\CRM\Enums\ContactType;
use App\Domain\CRM\Models\Contact;
use App\Domain\Finance\Enums\PaymentMethodType;
use App\Domain\Finance\Models\PaymentMethod;
use App\Domain\Payroll\Actions\GiveAdvance;
use App\Domain\Payroll\Services\AdvanceLimit;
use App\Filament\Admin\Support\PaymentActions;
use App\Filament\Support\DomainGuard;
use App\Filament\Support\UserLocations;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** "Give advance" modal, on the advances list and on an employee's page. */
final class AdvanceActions
{
    /** @param  ?Closure(): Contact  $employee  fixed employee (employee page), or null to pick one */
    public static function give(?Closure $employee = null): Action
    {
        $branch = fn (Get $get) => filled($get('location_id')) ? (int) $get('location_id') : null;

        return Action::make('giveAdvance')->label(__('Give advance'))->icon('heroicon-o-hand-raised')->color('warning')
            ->visible(function (): bool {
                $user = auth()->user();

                // the advance carries its own payment voucher: giving advances is enough (a cashier's comes out of their shift)
                return $user !== null && $user->can('advances.create');
            })
            ->schema(fn () => [
                Grid::make(2)->schema([
                    Select::make('contact_id')->label(__('Employee'))->required()->searchable()
                        ->options(fn () => self::employees()->orderBy('name')->pluck('name', 'id'))->live()
                        ->visible($employee === null),
                    Select::make('location_id')->label(__('Location'))->required()->options(fn () => UserLocations::options())
                        ->default(fn () => ($employee ? $employee()->employeeProfile?->location_id : null) ?? UserLocations::first())
                        ->live()->afterStateUpdated(fn (Get $get, Set $set) => PaymentActions::resetSource($get, $set, $branch)),
                    TextInput::make('amount')->label(__('Amount'))->numeric()->minValue(0.01)->required()
                        ->helperText(function (Get $get) use ($employee) {
                            $id = $employee ? $employee()->id : $get('contact_id');
                            $contact = filled($id) ? Contact::query()->with('employeeProfile')->find($id) : null;
                            if ($contact === null) {
                                return null;
                            }
                            $f = app(AdvanceLimit::class)->for($contact, now());

                            return $f['limit'] === null ? __('Salary not set: no advances')
                                : __('Available this month: :available of :limit', ['available' => number_format((float) (string) $f['available'], 2),
                                    'limit' => number_format((float) (string) $f['limit'], 2)]);
                        }),
                    TextInput::make('installment_amount')->label(__('Monthly installment'))->numeric()->minValue(0.01)
                        ->helperText(__('Deducted from each payroll. Leave empty to deduct it all from the next one.')),
                    Select::make('payment_method_id')->label(__('Payment method'))->required()
                        ->options(fn () => PaymentMethod::query()->where('is_active', true)->where('type', '!=', PaymentMethodType::Advance)->orderBy('sort')->pluck('name', 'id'))
                        ->default(fn () => PaymentMethod::query()->where('type', PaymentMethodType::Cash)->value('id'))
                        ->live()->afterStateUpdated(fn (Get $get, Set $set) => PaymentActions::resetSource($get, $set, $branch)),
                    PaymentActions::sourceField($branch),
                    PaymentActions::boxField($branch),
                    DateTimePicker::make('advance_date')->label(__('Date'))->default(now())->required(),
                ]),
                Textarea::make('note')->label(__('Note'))->rows(2),
            ])
            ->action(function (array $data) use ($employee) {
                abort_unless(array_key_exists((int) $data['location_id'], UserLocations::options()), 403);
                abort_unless(self::employees()->whereKey($employee ? $employee()->id : (int) $data['contact_id'])->exists(), 403);
                $advance = DomainGuard::run(fn () => app(GiveAdvance::class)->handle([
                    'contact_id' => $employee ? $employee()->id : (int) $data['contact_id'],
                    'location_id' => (int) $data['location_id'],
                    'amount' => $data['amount'],
                    'installment_amount' => $data['installment_amount'] ?? null,
                    'payment_method_id' => (int) $data['payment_method_id'],
                    'account_id' => PaymentActions::chosenBox($data, (int) $data['location_id']),
                    'advance_date' => Carbon::parse($data['advance_date']),
                    'note' => $data['note'] ?? null,
                ]));
                Notification::make()->success()->title(__('Advance :number recorded', ['number' => $advance->number]))
                    ->actions([Action::make('print')->label(__('Print voucher'))->url(route('vouchers.print', $advance->payment_id), true)])
                    ->send();

            });
    }

    /** The active employees the user may give an advance to: those of their own branches, every one for whoever works at all. */
    public static function employees(): Builder
    {
        $user = auth()->user();

        return Contact::query()->where('type', ContactType::Employee)->where('is_active', true)
            ->when($user instanceof User && ! $user->isSuperAdmin() && ! $user->can('locations.access_all'), fn (Builder $query) => $query
                ->whereHas('employeeProfile', fn (Builder $profile) => $profile->whereIn('location_id', $user->accessibleLocations()->select('id'))));
    }
}
