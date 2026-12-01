<?php

namespace App\Http\Controllers;

use App\Domain\Finance\Models\Payment;
use App\Domain\Foundation\Models\Currency;
use App\Domain\Printing\Services\PrintLayout;
use App\Models\User;
use App\Settings\GeneralSettings;
use App\Support\ArabicAmountInWords;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Printable receipt / payment voucher (سند قبض / سند صرف) with the amount in words. */
class VoucherPrintController
{
    public function __invoke(Request $request, Payment $payment): View
    {
        $user = $request->user();
        // whoever made it may print it (a cashier's income receipt from the till)
        abort_unless($user instanceof User && ($user->can('payments.view') || $payment->created_by === $user->id), 403);

        $payment->load(['contact', 'counterAccount', 'paymentMethod', 'account', 'location', 'creator', 'allocations.allocatable']);
        $settings = app(GeneralSettings::class);

        // `?receipt=1`: the branch's thermal receipt (a voucher taken at the till), else the A4 voucher
        $layout = $request->boolean('receipt') ? PrintLayout::resolve($payment->location, true) : null;

        return view($layout ? 'print.voucher-receipt' : 'finance.voucher', [
            'payment' => $payment,
            'layout' => $layout,
            'logo' => $layout && ! $layout->show('show_logo') ? null : $settings->logoDataUri(),
            'settings' => $settings,
            'symbol' => Currency::query()->where('code', $settings->currency_code)->value('symbol') ?? $settings->currency_code,
            'words' => ArabicAmountInWords::money($payment->amount, $settings->currency_code),
            'autoPrint' => $request->boolean('print', true),
        ]);
    }
}
