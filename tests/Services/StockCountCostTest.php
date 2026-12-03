<?php

declare(strict_types=1);

/*
| The atAverageCost item option a full stock count uses for extra stock
| (issue #1): valued at the running average, read after the products are locked.
*/

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Errors\ConflictError;
use App\Domain\Errors\ValidationError;
use App\Enums\AdjustmentReason;
use App\Services\StockAdjustmentService;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop;

const COUNT_DAY = '2026-08-16';

beforeEach(function () {
    $this->actor = Shop::owner();
    $this->count = fn (array $items): array => StockAdjustmentService::createStockAdjustment(
        ['businessDate' => COUNT_DAY, 'reason' => AdjustmentReason::CountCorrection, 'items' => $items],
        $this->actor,
    );
});

describe('extra stock valued at the average cost', function () {
    // protects: extra stock found in a count is worth what the books say one unit is worth, to the pesewa.
    // fails_when: the value is truncated, uses the cost price, or skips the journal.
    // no_claim: none beyond protects.
    it('values 3 extra units of 10 worth 10.00 at 3.00, rounding half away from zero', function () {
        $id = Shop::product($this->actor, 'Milo 400g');
        Shop::openingStock($this->actor, $id, 10_000, 1_000, COUNT_DAY);
        $inventoryBefore = Shop::balance(ChartOfAccounts::INVENTORY);

        $result = ($this->count)([['productId' => $id, 'direction' => 'IN', 'qty' => 3_000, 'atAverageCost' => true]]);

        expect($result['totalInValue'])->toBe(300)
            ->and(Shop::balance(ChartOfAccounts::INVENTORY) - $inventoryBefore)->toBe(300)
            ->and((int) Shop::productRow($id)->qty_on_hand_milli)->toBe(13_000)
            ->and((int) Shop::productRow($id)->stock_value_minor)->toBe(1_300);

        // 3 units worth 1.00 in all: one extra unit is 0.333..., which rounds to 0.33.
        $odd = Shop::product($this->actor, 'Odd');
        Shop::openingStock($this->actor, $odd, 3_000, 100, COUNT_DAY);
        expect(($this->count)([['productId' => $odd, 'direction' => 'IN', 'qty' => 1_000, 'atAverageCost' => true]])['totalInValue'])->toBe(33);
    });

    // protects: a product the books hold none of cannot be valued at a made-up average.
    // fails_when: it posts at zero, or at the cost price, without a typed value.
    // no_claim: does not cover the screen asking for the value; StockCountTest does.
    it('refuses a product with no stock in the books and posts nothing', function () {
        $id = Shop::product($this->actor, 'Empty shelf');

        expect(fn () => ($this->count)([['productId' => $id, 'direction' => 'IN', 'qty' => 5_000, 'atAverageCost' => true]]))
            ->toThrow(ValidationError::class, '"Empty shelf" has no stock in the books');
        expect((int) Shop::productRow($id)->qty_on_hand_milli)->toBe(0)
            ->and(DB::table('stock_adjustments')->count())->toBe(0);
    });

    // protects: the option only means "value this incoming stock"; it cannot reprice a shortage or override a typed value.
    // fails_when: an OUT line or a line with totalCost is accepted with the flag.
    // no_claim: none beyond protects.
    it('refuses the option on stock going out and alongside a typed value', function () {
        $id = Shop::product($this->actor, 'Sugar');
        Shop::openingStock($this->actor, $id, 10_000, 1_000, COUNT_DAY);

        expect(fn () => ($this->count)([['productId' => $id, 'direction' => 'OUT', 'qty' => 1_000, 'atAverageCost' => true]]))
            ->toThrow(ValidationError::class, 'Only stock coming in')
            ->and(fn () => ($this->count)([['productId' => $id, 'direction' => 'IN', 'qty' => 1_000, 'totalCost' => 50, 'atAverageCost' => true]]))
            ->toThrow(ValidationError::class, 'Only stock coming in');
    });

    // protects: the average is read when the count posts, not when the screen opened.
    // fails_when: a purchase entered during the count leaves the extra stock at the old average.
    // no_claim: runs in one process; tests/Processes covers real concurrent writers for the lock itself.
    it('uses the average as it stands when the count is posted', function () {
        $id = Shop::product($this->actor, 'Rice');
        Shop::openingStock($this->actor, $id, 10_000, 1_000, COUNT_DAY); // 1.00 a unit
        Shop::openingStock($this->actor, $id, 10_000, 3_000, COUNT_DAY); // now 2.00 a unit

        expect(($this->count)([['productId' => $id, 'direction' => 'IN', 'qty' => 2_000, 'atAverageCost' => true]])['totalInValue'])->toBe(400);
    });
});

describe('the same count sent twice', function () {
    $send = fn (array $items, string $ref): array => StockAdjustmentService::createStockAdjustment(
        ['businessDate' => COUNT_DAY, 'reason' => AdjustmentReason::CountCorrection, 'clientRef' => $ref, 'items' => $items],
        test()->actor,
    );

    // protects: a count posted again under the same reference answers with the adjustment it already made.
    // fails_when: the second send posts the differences again, or answers with a different document.
    // no_claim: runs in one process; the unique index is what holds against two at once.
    it('answers a repeat with the first adjustment and moves stock once', function () use ($send) {
        $id = Shop::product($this->actor, 'Sugar');
        Shop::openingStock($this->actor, $id, 10_000, 1_000, COUNT_DAY);
        $items = [['productId' => $id, 'direction' => 'OUT', 'qty' => 2_000]];

        $first = $send($items, 'count-abc');
        $again = $send($items, 'count-abc');

        expect($again['adjustmentId'])->toBe($first['adjustmentId'])
            ->and($again['adjustmentNo'])->toBe($first['adjustmentNo'])
            ->and($again['totalOutValue'])->toBe($first['totalOutValue'])
            ->and(DB::table('stock_adjustments')->where('reason', 'COUNT_CORRECTION')->count())->toBe(1)
            ->and((int) Shop::productRow($id)->qty_on_hand_milli)->toBe(8_000);
    });

    // protects: a count that was voided since is not quietly answered as if it still stood.
    // fails_when: the repeat returns the voided adjustment, or posts the count a second time.
    // no_claim: none beyond protects.
    it('refuses a repeat of a count that has been voided since', function () use ($send) {
        $id = Shop::product($this->actor, 'Salt');
        Shop::openingStock($this->actor, $id, 10_000, 1_000, COUNT_DAY);
        $items = [['productId' => $id, 'direction' => 'OUT', 'qty' => 2_000]];
        $first = $send($items, 'count-void');
        StockAdjustmentService::voidStockAdjustment($first['adjustmentId'], 'Counted the wrong shelf', $this->actor);

        expect(fn () => $send($items, 'count-void'))->toThrow(ConflictError::class, 'voided since');
        expect((int) Shop::productRow($id)->qty_on_hand_milli)->toBe(10_000);
    });
});
