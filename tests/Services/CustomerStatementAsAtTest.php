<?php

declare(strict_types=1);

/*
| PLAN D33: a customer statement as at a past date shows each invoice, and
| the total, as they stood that day, by the same rule as receivables ageing
| (D32, SaleService::getOutstandingBySale with asAt).
*/

use App\Services\CustomerPaymentService;
use App\Services\CustomerService;
use App\Services\Reporting\LedgerService;
use App\Services\ReturnsService;
use App\Services\SaleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop;

beforeEach(function () {
    $this->actor = Shop::owner();
    $this->cash = Shop::paymentAccount('CASH');
    $this->product = Shop::product($this->actor, 'Rice 5kg', 6_000, 10_000, ['unit' => 'bag']);
    Shop::openingStock($this->actor, $this->product, 10_000, 60_000, '2026-01-01');
    $this->customer = Shop::customer($this->actor, 'Mensah Provisions');
    // An invoice of 100.00 on 5 Jan, 60.00 paid on 20 Jan.
    $this->sale = SaleService::createSale([
        'businessDate' => '2026-01-05', 'customerId' => $this->customer,
        'items' => [['productId' => $this->product, 'qty' => 1000]], 'tenders' => [],
    ], $this->actor)['saleId'];
    $this->payment = CustomerPaymentService::recordCustomerPayment([
        'customerId' => $this->customer, 'businessDate' => '2026-01-20', 'paymentAccountId' => $this->cash, 'amount' => 6_000,
        'allocations' => [['saleId' => $this->sale, 'amount' => 6_000]],
    ], $this->actor)['paymentId'];
    $this->owed = function (?string $asAt): array {
        $s = CustomerPaymentService::getCustomerStatement($this->customer, $asAt);

        return [array_column($s['rows'], 'outstanding', 'id'), $s['balance'], $s['agrees']];
    };
});

it('shows an invoice on a statement as at a past date as owed before a later payment', function () {
    expect(($this->owed)('2026-01-15'))->toBe([[$this->sale => 10_000], 10_000, true])
        ->and(($this->owed)('2026-01-20'))->toBe([[$this->sale => 4_000], 4_000, true]);
});

it('counts a payment voided after the statement date', function () {
    CustomerPaymentService::voidCustomerPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));

    expect(($this->owed)('2026-01-31'))->toBe([[$this->sale => 4_000], 4_000, true])
        ->and(($this->owed)('2026-02-03'))->toBe([[$this->sale => 10_000], 10_000, true]);
});

it('keeps a sale voided after the statement date on the statement', function () {
    // A sale with a payment on it can only be voided once the payment is.
    CustomerPaymentService::voidCustomerPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));
    SaleService::voidSale($this->sale, 'wrong customer', $this->actor, Carbon::parse('2026-02-03 11:00:00'));

    $aged = collect(LedgerService::getReceivablesAgeing('2026-01-31'))->firstWhere('partyId', $this->customer)['total'] ?? 0;
    expect(($this->owed)('2026-01-31'))->toBe([[$this->sale => 4_000], 4_000, true])
        ->and($aged)->toBe(4_000);
});

it('totals a statement as at a date to the customer\'s receivables ageing on that date', function () {
    $other = Shop::customer($this->actor, 'Ama Stores');
    SaleService::createSale(['businessDate' => '2026-01-08', 'customerId' => $other, 'items' => [['productId' => $this->product, 'qty' => 2000]], 'tenders' => []], $this->actor);
    $second = SaleService::createSale(['businessDate' => '2026-01-25', 'customerId' => $this->customer, 'items' => [['productId' => $this->product, 'qty' => 3000]], 'tenders' => []], $this->actor)['saleId'];
    CustomerPaymentService::recordCustomerPayment([
        'customerId' => $this->customer, 'businessDate' => '2026-02-10', 'paymentAccountId' => $this->cash, 'amount' => 30_000,
        'allocations' => [['saleId' => $second, 'amount' => 30_000]],
    ], $this->actor);
    CustomerPaymentService::voidCustomerPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));

    foreach (['2026-01-04', '2026-01-15', '2026-01-20', '2026-01-31', '2026-02-03', '2026-02-10'] as $asAt) {
        $aged = collect(LedgerService::getReceivablesAgeing($asAt))->firstWhere('partyId', $this->customer)['total'] ?? 0;
        $statement = CustomerPaymentService::getCustomerStatement($this->customer, $asAt);
        expect([$asAt, $statement['balance'], $statement['rowsTotal']])->toBe([$asAt, $aged, $aged]);
    }
});

it('leaves a statement with no as-at date as it stands today', function () {
    CustomerPaymentService::voidCustomerPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));

    expect(($this->owed)(null))->toBe([[$this->sale => 10_000], 10_000, true])
        ->and(CustomerService::getCustomerBalance($this->customer))->toBe(10_000);
});

it('ties an overpaid customer to the ledger with the advance as its own line', function () {
    DB::table('business_settings')->where('id', 1)->update(['allow_overpayment' => true]);
    CustomerPaymentService::recordCustomerPayment(['customerId' => $this->customer, 'businessDate' => '2026-01-21', 'paymentAccountId' => $this->cash, 'amount' => 9_000], $this->actor);
    $s = CustomerPaymentService::getCustomerStatement($this->customer, null);

    expect([$s['rows'], $s['advance'], $s['rowsTotal'], $s['balance'], $s['agrees']])->toBe([[], 5_000, -5_000, -5_000, true])
        ->and(CustomerService::getCustomerBalance($this->customer))->toBe(-5_000);
});

it('still warns when the invoices and the ledger genuinely disagree', function () {
    // The sale's receivable line tagged to another customer behind the statement's back.
    $other = Shop::customer($this->actor, 'Ama Stores');
    DB::table('journal_lines')->where('customer_id', $this->customer)->where('debit_minor', 10_000)->update(['customer_id' => $other]);
    $s = CustomerPaymentService::getCustomerStatement($this->customer, null);

    expect([$s['rowsTotal'], $s['balance'], $s['agrees']])->toBe([4_000, -6_000, false]);
});

it('shows an advance on an as-at statement only between its date and a later void', function () {
    DB::table('business_settings')->where('id', 1)->update(['allow_overpayment' => true]);
    $over = CustomerPaymentService::recordCustomerPayment(['customerId' => $this->customer, 'businessDate' => '2026-01-21', 'paymentAccountId' => $this->cash, 'amount' => 9_000], $this->actor)['paymentId'];
    CustomerPaymentService::voidCustomerPayment($over, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));
    $at = fn (string $d) => (fn ($s) => [$s['advance'], $s['rowsTotal'], $s['balance'], $s['agrees']])(CustomerPaymentService::getCustomerStatement($this->customer, $d));

    expect($at('2026-01-20'))->toBe([0, 4_000, 4_000, true])
        ->and($at('2026-01-31'))->toBe([5_000, -5_000, -5_000, true])
        ->and($at('2026-02-03'))->toBe([0, 4_000, 4_000, true]);
});

it('counts a backdated payment set against a later invoice as an advance before that invoice existed', function () {
    $later = SaleService::createSale([
        'businessDate' => '2026-02-10', 'customerId' => $this->customer,
        'items' => [['productId' => $this->product, 'qty' => 1000]], 'tenders' => [],
    ], $this->actor)['saleId'];
    CustomerPaymentService::recordCustomerPayment([
        'customerId' => $this->customer, 'businessDate' => '2026-02-01', 'paymentAccountId' => $this->cash, 'amount' => 14_000,
        'allocations' => [['saleId' => $this->sale, 'amount' => 4_000], ['saleId' => $later, 'amount' => 10_000]],
    ], $this->actor);
    $s = CustomerPaymentService::getCustomerStatement($this->customer, '2026-02-05');

    expect([$s['rows'], $s['advance'], $s['rowsTotal'], $s['balance'], $s['agrees']])->toBe([[], 10_000, -10_000, -10_000, true]);
});

it('does not let an over-allocated payment cancel out a real mismatch', function () {
    // Allocations of 80.00 on a 60.00 payment, written behind the service's back.
    DB::table('customer_payment_allocations')->where('payment_id', $this->payment)->update(['amount_minor' => 8_000]);
    $s = CustomerPaymentService::getCustomerStatement($this->customer, null);

    expect([$s['advance'], $s['rowsTotal'], $s['balance'], $s['agrees']])->toBe([0, 2_000, 4_000, false]);
});

it('ties a customer in credit from a return on account to the ledger, with the credit as its own line', function () {
    // 40.00 still owed, then the whole 100.00 bag comes back on account: 60.00 in the customer's favour.
    $item = SaleService::getSale($this->sale)['items'][0]['id'];
    ReturnsService::createCustomerReturn($this->sale, ['businessDate' => '2026-02-01', 'items' => [['itemId' => $item, 'qty' => 1_000]], 'refunds' => []], $this->actor);
    $at = fn (?string $d) => (fn ($s) => [array_column($s['rows'], 'outstanding', 'id'), $s['returnCredit'], $s['rowsTotal'], $s['balance'], $s['agrees']])(CustomerPaymentService::getCustomerStatement($this->customer, $d));

    expect($at(null))->toBe([[], 6_000, -6_000, -6_000, true])
        ->and($at('2026-01-31'))->toBe([[$this->sale => 4_000], 0, 4_000, 4_000, true])
        ->and($at('2026-02-01'))->toBe([[], 6_000, -6_000, -6_000, true])
        ->and(CustomerService::getCustomerBalance($this->customer))->toBe(-6_000);
});
