<?php

declare(strict_types=1);

/*
| The full stock count (issue #1): the count sheet and the count screen, which
| posts the differences as one Stock count correction.
*/

use App\Domain\Accounting\ChartOfAccounts;
use App\Livewire\Inventory\Count;
use App\Models\User;
use App\Services\Actor;
use App\Services\CatalogService;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Shop;

beforeEach(function () {
    $this->ownerId = owner();
    $this->actor = new Actor($this->ownerId, 'kwame');
    $this->screen = fn () => Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Count::class);
    // 21 tins of milk at GHS 5.00 each.
    $this->milk = Shop::product($this->actor, 'Milk tin', 500, 800);
    Shop::openingStock($this->actor, $this->milk, 21_000, 10_500);
    $this->adjustments = fn (): int => DB::table('stock_adjustments')->where('reason', 'COUNT_CORRECTION')->count();
});

// protects: a shortage is posted at the average cost, on both sides of the books.
// fails_when: the wrong quantity, value or account moves, or the screen does not land on the adjustment.
// no_claim: none beyond protects.
it('posts a shortage of 9 at GHS 5.00 each as one stock count correction', function () {
    $inventory = Shop::balance(ChartOfAccounts::INVENTORY);
    $shrinkage = Shop::balance(ChartOfAccounts::INVENTORY_SHRINKAGE);

    ($this->screen)()->set("rows.{$this->milk}.loose", '12')->call('save')->assertHasNoErrors()->assertRedirect();

    $adjustment = DB::table('stock_adjustments')->where('reason', 'COUNT_CORRECTION')->sole();
    $line = DB::table('stock_adjustment_items')->where('adjustment_id', $adjustment->id)->sole();
    expect($line->direction)->toBe('OUT')->and((int) $line->qty_milli)->toBe(9_000)->and((int) $line->total_cost_minor)->toBe(4_500)
        ->and($inventory - Shop::balance(ChartOfAccounts::INVENTORY))->toBe(4_500)
        ->and(Shop::balance(ChartOfAccounts::INVENTORY_SHRINKAGE) - $shrinkage)->toBe(4_500)
        ->and((int) Shop::productRow($this->milk)->qty_on_hand_milli)->toBe(12_000)
        ->and($adjustment->note)->toContain('1 product counted');
});

// protects: extra stock is valued at the average without the counter typing a value.
// fails_when: it asks for a value, or posts at the cost price instead of the average.
// no_claim: the rounding itself is covered by StockCountCostTest.
it('posts 3 extra units of a product worth 10.00 for 10 at 3.00', function () {
    $rice = Shop::product($this->actor, 'Rice', 50, 80);
    Shop::openingStock($this->actor, $rice, 10_000, 1_000);

    ($this->screen)()->set("rows.{$rice}.loose", '13')->call('save')->assertHasNoErrors();

    $line = DB::table('stock_adjustment_items')->where('product_id', $rice)->where('direction', 'IN')->latest('id')->first();
    expect((int) $line->qty_milli)->toBe(3_000)->and((int) $line->total_cost_minor)->toBe(300);
});

// protects: a product the books hold none of (or below zero) cannot be posted without a value someone typed.
// fails_when: it posts at zero, or the typed value is ignored, or the IN quantity ignores the negative shelf.
// no_claim: none beyond protects.
it('asks for a value when the books hold nothing, then posts what was typed', function () {
    $empty = Shop::product($this->actor, 'Empty shelf');
    $negative = Shop::product($this->actor, 'Oversold');
    Shop::setting('allow_negative_stock', true);
    Shop::openingStock($this->actor, $negative, 1_000, 100);
    Shop::stockOut($this->actor, $negative, 3_000); // books now -2

    ($this->screen)()->set("rows.{$empty}.loose", '5')->call('save')
        ->assertHasErrors(['form' => '"Empty shelf" has no stock in the books, so it has no average cost. Enter the value of the extra stock.']);
    expect(($this->adjustments)())->toBe(0);

    ($this->screen)()->set("rows.{$empty}.loose", '5')->set("rows.{$empty}.value", '25.00')
        ->set("rows.{$negative}.loose", '5')->set("rows.{$negative}.value", '7.00')
        ->call('save')->assertHasNoErrors();

    $lines = DB::table('stock_adjustment_items')->whereIn('product_id', [$empty, $negative])->where('direction', 'IN')->get()->keyBy('product_id');
    expect((int) $lines[$empty]->qty_milli)->toBe(5_000)->and((int) $lines[$empty]->total_cost_minor)->toBe(2_500)
        ->and((int) $lines[$negative]->qty_milli)->toBe(7_000)->and((int) $lines[$negative]->total_cost_minor)->toBe(700);
});

// protects: a blank row means "not counted", and 0 means "the shelf is empty".
// fails_when: a blank row is treated as zero and wipes out stock, or a typed 0 is skipped.
// no_claim: none beyond protects.
it('skips blank rows and takes a typed 0 as an empty shelf', function () {
    $oil = Shop::product($this->actor, 'Oil');
    Shop::openingStock($this->actor, $oil, 4_000, 800);

    ($this->screen)()->set("rows.{$oil}.loose", '0')->call('save')->assertHasNoErrors();

    $lines = DB::table('stock_adjustment_items')->join('stock_adjustments', 'stock_adjustments.id', '=', 'stock_adjustment_items.adjustment_id')
        ->where('stock_adjustments.reason', 'COUNT_CORRECTION')->get();
    expect($lines)->toHaveCount(1)
        ->and((int) $lines[0]->product_id)->toBe($oil)->and((int) $lines[0]->qty_milli)->toBe(4_000)
        ->and((int) Shop::productRow($this->milk)->qty_on_hand_milli)->toBe(21_000);
});

// protects: cartons and loose units add up in the base unit.
// fails_when: cartons are taken as single units, or the carton box is offered for a product without one.
// no_claim: none beyond protects.
it('adds 2 cartons of 24 and 5 loose to 53, and refuses cartons for a product without a carton size', function () {
    $evap = CatalogService::createProduct(['name' => 'Evaporated Milk', 'unit' => 'tin', 'altUnit' => 'Carton', 'altFactor' => 24_000, 'costPrice' => 100, 'sellingPrice' => 150], $this->actor);
    Shop::openingStock($this->actor, $evap, 50_000, 5_000);

    ($this->screen)()->set("rows.{$this->milk}.cartons", '1')->call('save')
        ->assertHasErrors(['form' => '"Milk tin" has no carton size. Count it in pcs.']);

    ($this->screen)()->set("rows.{$evap}.cartons", '2')->set("rows.{$evap}.loose", '5')->call('save')->assertHasNoErrors();
    expect((int) Shop::productRow($evap)->qty_on_hand_milli)->toBe(53_000);
});

// protects: a sale made after the screen opened but before the shelf was counted is not taken off a second time.
// fails_when: the books are frozen when the screen opens, so the 3 sold are posted again as a shortage.
// no_claim: the sale here is a stock-out adjustment standing in for a till sale; both move stock the same way.
it('takes the books for a product when its count is typed, so a sale before that is not counted twice', function () {
    $screen = ($this->screen)(); // books 21 when the screen opens
    Shop::stockOut($this->actor, $this->milk, 3_000); // 3 sold before this shelf is counted: 18 on the shelf and in the books

    $screen->set("rows.{$this->milk}.loose", '18')->call('save')->assertHasNoErrors()
        ->assertSee('The count matches the books. Nothing to post.');

    expect(($this->adjustments)())->toBe(0)
        ->and((int) Shop::productRow($this->milk)->qty_on_hand_milli)->toBe(18_000);
});

// protects: a sale made after a shelf was counted and typed, but before posting, does not distort that row.
// fails_when: the difference is taken against the books at save time, writing the sale off a second time.
// no_claim: the sale here is a stock-out adjustment standing in for a till sale.
it('keeps the books as they were when the row was typed, so a sale before posting is not counted twice', function () {
    $screen = ($this->screen)()->set("rows.{$this->milk}.loose", '15'); // books 21 when typed: 6 short
    Shop::stockOut($this->actor, $this->milk, 3_000); // 3 sold before posting: books 18, shelf 12

    $screen->call('save')->assertHasNoErrors();

    $line = DB::table('stock_adjustment_items')->join('stock_adjustments', 'stock_adjustments.id', '=', 'stock_adjustment_items.adjustment_id')
        ->where('stock_adjustments.reason', 'COUNT_CORRECTION')->sole();
    expect((int) $line->qty_milli)->toBe(6_000)
        ->and((int) Shop::productRow($this->milk)->qty_on_hand_milli)->toBe(12_000);
});

// protects: clearing a row and typing it again takes the books afresh, as a new count of that shelf.
// fails_when: the first figure sticks, so a sale between the two counts is written off again.
// no_claim: none beyond protects.
it('takes the books again when a row is cleared and counted again', function () {
    $screen = ($this->screen)()->set("rows.{$this->milk}.loose", '20')->set("rows.{$this->milk}.loose", '');
    Shop::stockOut($this->actor, $this->milk, 3_000); // books 18

    $screen->set("rows.{$this->milk}.loose", '18')->call('save')->assertHasNoErrors();
    expect(($this->adjustments)())->toBe(0);
});

// protects: the same count posted twice (a second press after a lost reply, or the page brought back) is one adjustment.
// fails_when: a second save posts every difference again.
// no_claim: two different count screens are two counts; that is not guarded.
it('posts a count once, however many times it is sent', function () {
    $screen = ($this->screen)()->set("rows.{$this->milk}.loose", '12');
    $screen->call('save')->assertHasNoErrors();
    $screen->call('save')->assertHasNoErrors()->assertRedirect();

    expect(($this->adjustments)())->toBe(1)
        ->and((int) Shop::productRow($this->milk)->qty_on_hand_milli)->toBe(12_000);
});

// protects: one count is one document: one ADJ, one journal entry, one audit row, however many products differ.
// fails_when: each difference becomes its own adjustment or entry.
// no_claim: none beyond protects.
it('posts every difference of one count in a single adjustment and journal entry', function () {
    $ids = [];
    foreach (range(1, 6) as $n) {
        $ids[$n] = Shop::product($this->actor, "Item {$n}");
        Shop::openingStock($this->actor, $ids[$n], 10_000, 1_000);
    }
    $screen = ($this->screen)();
    foreach ($ids as $n => $id) {
        $screen->set("rows.{$id}.loose", (string) (10 - $n));
    }
    $screen->set("rows.{$this->milk}.loose", '21')->call('save')->assertHasNoErrors();

    $adjustment = DB::table('stock_adjustments')->where('reason', 'COUNT_CORRECTION')->sole();
    expect(DB::table('stock_adjustment_items')->where('adjustment_id', $adjustment->id)->count())->toBe(6)
        ->and(DB::table('journal_entries')->where('source_type', 'STOCK_ADJUSTMENT')->where('source_id', $adjustment->id)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('entity_type', 'stock_adjustment')->where('entity_id', (string) $adjustment->id)->count())->toBe(1)
        ->and($adjustment->note)->toContain('7 products counted');
    Shop::assertBooksHealthy('after a count of seven products');
});

// protects: a count that matches the books posts nothing.
// fails_when: an empty adjustment or journal entry is written.
// no_claim: none beyond protects.
it('posts nothing when the count matches the books, and asks for a count when nothing was typed', function () {
    ($this->screen)()->call('save')->assertHasErrors('form');
    ($this->screen)()->set("rows.{$this->milk}.loose", '21')->call('save')->assertHasNoErrors()
        ->assertSee('The count matches the books. Nothing to post.')->assertNoRedirect();
    expect(($this->adjustments)())->toBe(0);
});

// protects: only someone with the inventory create right can count, and the sheet hides the book figures.
// fails_when: a view-only user reaches either page or can post a count, or the sheet shows book quantities.
// no_claim: none beyond protects.
it('lets only the inventory create right in, and prints a sheet without book figures', function () {
    $viewOnly = staff(['inventory' => viewOnly()]);
    signedIn($viewOnly)->get('/inventory/count')->assertRedirect('/no-access?area=inventory');
    $this->get('/inventory/count/sheet')->assertRedirect('/no-access?area=inventory');
    Livewire::actingAs(User::query()->findOrFail($viewOnly))->test(Count::class)->assertForbidden();

    $archived = Shop::product($this->actor, 'Old stock');
    Shop::openingStock($this->actor, $archived, 2_000, 200);
    DB::table('products')->where('id', $archived)->update(['is_active' => false]);
    $gone = Shop::product($this->actor, 'Archived and empty');
    DB::table('products')->where('id', $gone)->update(['is_active' => false]);

    signedIn($this->ownerId)->get('/inventory/count/sheet')->assertOk()
        ->assertSee('Stock count sheet')->assertSee('Milk tin')->assertSee('Old stock')->assertDontSee('Archived and empty')
        ->assertDontSee('21 pcs');
    $this->get('/inventory/count')->assertOk()->assertSee('21 pcs');
});

// protects: extra stock found on an item that sold out after it was counted can still be posted, at a typed value.
// fails_when: the screen sends it at the average cost, which no longer exists, and offers no box to type a value in.
// no_claim: the sale here is a stock-out adjustment standing in for a till sale.
it('asks for a value when an item counted as extra sells out before the count is posted', function () {
    $rice = Shop::product($this->actor, 'Rice');
    Shop::openingStock($this->actor, $rice, 10_000, 1_000);
    $screen = ($this->screen)()->set("rows.{$rice}.loose", '12'); // books 10 when typed: 2 extra
    Shop::stockOut($this->actor, $rice, 10_000); // the last 10 sold before posting: books 0

    $screen->call('save')
        ->assertHasErrors(['form' => '"Rice" has sold out since it was counted, so it has no average cost. Enter the value of the extra stock.'])
        ->assertSeeHtml("id=\"value-{$rice}\"");
    expect(($this->adjustments)())->toBe(0);

    $screen->set("rows.{$rice}.value", '4.00')->call('save')->assertHasNoErrors();
    $line = DB::table('stock_adjustment_items')->where('product_id', $rice)->where('direction', 'IN')->latest('id')->first();
    expect((int) $line->qty_milli)->toBe(2_000)->and((int) $line->total_cost_minor)->toBe(400)
        ->and((int) Shop::productRow($rice)->qty_on_hand_milli)->toBe(2_000);
});

// protects: pressing Enter in a count box moves to the next box instead of posting a half-typed count.
// fails_when: the form has no Enter handler, so the browser submits it on the first Enter.
// no_claim: the key press itself is checked in the browser; this only proves the handler is on the form.
it('keeps Enter in a count box from posting the form', function () {
    ($this->screen)()->assertSeeHtml('x-on:keydown.enter=');
});

// protects: a full count lists every stock-tracked product, however big the catalogue, and nothing that holds no stock.
// fails_when: the list stops at the first 500 products by name, so services sorted ahead of them push stock items off the count.
// no_claim: the products are written straight to the table; how they are created is covered elsewhere.
it('lists every stock-tracked product past the first 500, and leaves out services and empty archived ones', function () {
    $now = now();
    $rows = [];
    foreach (range(1, 520) as $n) {
        $rows[] = ['name' => sprintf('Aa service %03d', $n), 'unit' => 'pcs', 'track_inventory' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
    }
    foreach (range(1, 510) as $n) {
        $rows[] = ['name' => sprintf('Zz item %03d', $n), 'unit' => 'pcs', 'track_inventory' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
    }
    $rows[] = ['name' => 'Aa archived and empty', 'unit' => 'pcs', 'track_inventory' => true, 'is_active' => false, 'created_at' => $now, 'updated_at' => $now];
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('products')->insert($chunk);
    }
    $stranded = Shop::product($this->actor, 'Zz archived with stock');
    Shop::openingStock($this->actor, $stranded, 2_000, 200);
    DB::table('products')->where('id', $stranded)->update(['is_active' => false]);

    $names = array_column(Count::products(), 'name');
    expect($names)->toHaveCount(512) // the 510, the milk, and the archived one still holding stock
        ->toContain('Zz item 510', 'Milk tin', 'Zz archived with stock')
        ->not->toContain('Aa service 001', 'Aa archived and empty');

    ($this->screen)()->set("rows.{$stranded}.loose", '1')->call('save')->assertHasNoErrors();
    expect((int) Shop::productRow($stranded)->qty_on_hand_milli)->toBe(1_000);
    signedIn($this->ownerId)->get('/inventory/count/sheet')->assertOk()->assertSee('Zz item 510');
});

// protects: cartons counted against the carton size shown when they were typed.
// fails_when: a carton size corrected before posting turns the same 2 cartons into a different count.
// no_claim: the carton can only change while the product has nothing but opening stock (CatalogService).
it('counts cartons at the carton size they were typed against, if it changes before posting', function () {
    $evap = CatalogService::createProduct(['name' => 'Evaporated Milk', 'unit' => 'tin', 'altUnit' => 'Carton', 'altFactor' => 24_000, 'costPrice' => 100, 'sellingPrice' => 150], $this->actor);
    Shop::openingStock($this->actor, $evap, 50_000, 5_000);

    $screen = ($this->screen)()->set("rows.{$evap}.cartons", '2')->set("rows.{$evap}.loose", '1'); // 49 counted
    CatalogService::updateProduct($evap, ['name' => 'Evaporated Milk', 'unit' => 'tin', 'altUnit' => 'Carton', 'altFactor' => 12_000, 'costPrice' => 100, 'sellingPrice' => 150], $this->actor);

    $screen->call('save')->assertHasNoErrors();

    expect((int) Shop::productRow($evap)->qty_on_hand_milli)->toBe(49_000);
});

// protects: a count can write off stock whose only batch has passed its date, even when expired stock blocks the till.
// fails_when: the shortage is refused with the till's expired-stock message, so the count cannot be posted at all.
// no_claim: which batch a shortage comes from beyond "good stock first" (FEFO).
it('posts a shortage of stock that has expired, though expired stock blocks sales', function () {
    Shop::setting('expiry_blocks_sales', true);
    $yoghurt = Shop::product($this->actor, 'Yoghurt', 200, 300);
    Shop::move([
        'productId' => $yoghurt, 'direction' => 'IN', 'qty' => 4_000, 'totalCost' => 800, 'movementType' => 'ADJUSTMENT_IN', 'sourceType' => 'TEST',
        'businessDate' => '2025-12-01', 'occurredAt' => Clock::fromStamp('2025-12-01 09:00:00'), 'batch' => ['kind' => 'NEW', 'expiryDate' => '2026-01-01'],
    ]);

    ($this->screen)()->set("rows.{$yoghurt}.loose", '0')->call('save')->assertHasNoErrors()->assertRedirect();

    $line = DB::table('stock_adjustment_items')->where('product_id', $yoghurt)->sole();
    expect($line->direction)->toBe('OUT')->and((int) $line->qty_milli)->toBe(4_000)->and((int) $line->total_cost_minor)->toBe(800)
        ->and((int) Shop::productRow($yoghurt)->qty_on_hand_milli)->toBe(0)
        ->and((int) DB::table('product_batches')->where('product_id', $yoghurt)->sum('qty_milli'))->toBe(0);
});
