<?php

declare(strict_types=1);

/*
| A supplier statement: every movement on what the shop owes one supplier over
| a period, oldest first, with the balance after each line. It is read from the
| supplier's Accounts Payable lines, the same record as the balance, so the
| closing figure is always the supplier's balance on the last day.
*/

use App\Services\Reporting\LedgerService;
use App\Services\ReturnsService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop;

beforeEach(function () {
    Shop::setNoTax();
    $this->actor = Shop::owner();
    $this->cash = Shop::paymentAccount('CASH');
    $this->rice = Shop::product($this->actor, 'Rice 5kg', 6_500, 9_000, ['unit' => 'bag']);
    $this->supplier = Shop::supplier($this->actor, 'Makola Depot');
    // 500.00 owed before the books started.
    SupplierService::recordOpeningDebt($this->supplier, 50_000, '2026-01-02', $this->actor);
    // 10 bags at 65.00 on credit: 650.00.
    $this->purchase = Shop::purchase($this->actor, $this->supplier, [[$this->rice, 10_000, 6_500]], [], ['businessDate' => '2026-01-05'])['purchaseId'];
    // 300.00 paid.
    $this->payment = SupplierPaymentService::recordSupplierPayment([
        'supplierId' => $this->supplier, 'businessDate' => '2026-01-20', 'paymentAccountId' => $this->cash, 'amount' => 30_000,
    ], $this->actor)['paymentId'];
    // 2 bags sent back: 130.00 off the debt.
    ReturnsService::createSupplierReturn($this->purchase, [
        'businessDate' => '2026-01-25',
        'items' => [['itemId' => (int) DB::table('purchase_items')->where('purchase_id', $this->purchase)->value('id'), 'qty' => 2_000]],
        'refunds' => [],
    ], $this->actor);
    $this->lines = fn (array $statement): array => array_map(
        fn (array $l): array => [$l['date'], $l['increase'], $l['decrease'], $l['balance']],
        $statement['lines'],
    );
});

it('lists every movement oldest first with the balance after each', function () {
    $s = SupplierService::getSupplierStatement($this->supplier, '2026-01-01', '2026-01-31');

    expect($s['opening'])->toBe(0)
        ->and(($this->lines)($s))->toBe([
            ['2026-01-02', 50_000, 0, 50_000],
            ['2026-01-05', 65_000, 0, 115_000],
            ['2026-01-20', 0, 30_000, 85_000],
            ['2026-01-25', 0, 13_000, 72_000],
        ])
        ->and([$s['increase'], $s['decrease'], $s['closing']])->toBe([115_000, 43_000, 72_000]);
});

it('opens a later period with what was owed the day before it', function () {
    $s = SupplierService::getSupplierStatement($this->supplier, '2026-01-10', '2026-01-31');

    expect($s['opening'])->toBe(115_000)
        ->and(($this->lines)($s))->toBe([
            ['2026-01-20', 0, 30_000, 85_000],
            ['2026-01-25', 0, 13_000, 72_000],
        ])
        ->and($s['closing'])->toBe(72_000);
});

it('shows a voided payment as its own line on the day it was voided, putting the debt back', function () {
    SupplierPaymentService::voidSupplierPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));

    $january = SupplierService::getSupplierStatement($this->supplier, '2026-01-01', '2026-01-31');
    $february = SupplierService::getSupplierStatement($this->supplier, '2026-02-01', '2026-02-28');

    expect($january['closing'])->toBe(72_000)
        ->and(($this->lines)($february))->toBe([['2026-02-03', 30_000, 0, 102_000]])
        ->and($february['lines'][0]['detail'])->toContain('Void of')->toContain('cheque bounced');
});

it('closes on the supplier balance and agrees with payables ageing on every day', function () {
    SupplierPaymentService::voidSupplierPayment($this->payment, 'cheque bounced', $this->actor, Carbon::parse('2026-02-03 10:00:00'));

    expect(SupplierService::getSupplierStatement($this->supplier, '2026-01-01', '2026-11-30')['closing'])
        ->toBe(SupplierService::getSupplierBalance($this->supplier));
    foreach (['2026-01-01', '2026-01-02', '2026-01-05', '2026-01-20', '2026-01-25', '2026-02-03'] as $day) {
        $aged = collect(LedgerService::getPayablesAgeing($day))->firstWhere('partyId', $this->supplier)['total'] ?? 0;
        expect([$day, SupplierService::getSupplierStatement($this->supplier, '2026-01-01', $day)['closing']])->toBe([$day, $aged]);
    }
});

it('leaves out other suppliers and purchases paid in full at delivery', function () {
    $other = Shop::supplier($this->actor, 'Kumasi Wholesale');
    Shop::purchase($this->actor, $other, [[$this->rice, 1_000, 6_500]], [], ['businessDate' => '2026-01-06']);
    Shop::purchase($this->actor, $this->supplier, [[$this->rice, 1_000, 6_500]], [['paymentAccountId' => $this->cash, 'amount' => 6_500]], ['businessDate' => '2026-01-07']);

    $s = SupplierService::getSupplierStatement($this->supplier, '2026-01-01', '2026-01-31');

    expect(array_column($s['lines'], 'date'))->toBe(['2026-01-02', '2026-01-05', '2026-01-20', '2026-01-25'])
        ->and($s['closing'])->toBe(72_000);
});

it('names each line by its document', function () {
    $details = array_column(SupplierService::getSupplierStatement($this->supplier, '2026-01-01', '2026-01-31')['lines'], 'detail');

    expect($details[0])->toBe('Opening debt for Makola Depot')
        ->and($details[1])->toEndWith('on credit')
        ->and($details[2])->toEndWith('settles debt')
        ->and($details[3])->toEndWith('credited against what we owe');
});
