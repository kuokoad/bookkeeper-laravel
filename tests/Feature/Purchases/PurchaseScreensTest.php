<?php

declare(strict_types=1);

use App\Domain\Errors\InsufficientStockError;
use App\Livewire\Purchases\Create;
use App\Livewire\Purchases\Index;
use App\Livewire\Purchases\Show;
use App\Models\User;
use App\Services\Actor;
use App\Services\CatalogService;
use App\Services\InventoryService;
use App\Services\PurchaseService;
use App\Services\SupplierService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Shop;

beforeEach(function () {
    $this->ownerId = owner();
    $this->actor = new Actor($this->ownerId, 'kwame');
    $this->cash = Shop::paymentAccount('CASH');
    $this->supplierId = Shop::supplier($this->actor, 'Makola Depot');
    $this->other = Shop::supplier($this->actor, 'Kumasi Wholesale');
    $this->rice = Shop::product($this->actor, 'Rice 5kg', 5_000, 8_000);
    $this->oil = Shop::product($this->actor, 'Palm oil', 2_000, 3_000);
    // GHS 100.00 on credit from Makola, GHS 40.00 paid in cash to Kumasi.
    $this->credit = Shop::purchase($this->actor, $this->supplierId, [[$this->rice, 2_000, 5_000]]);
    $this->paid = Shop::purchase($this->actor, $this->other, [[$this->oil, 2_000, 2_000]], [['paymentAccountId' => $this->cash, 'amount' => 4_000]]);
});

it('lists purchases for somebody with the right and refuses everyone else', function () {
    $this->get('/purchases')->assertRedirect('/login');
    signedIn(staff(['products' => viewOnly()]))->get('/purchases')->assertRedirect('/no-access?area=purchases');
    signedIn(staff(['purchases' => viewOnly()], 'efua'))->get('/purchases?period=all')->assertOk()
        ->assertSee('What you bought, from whom, and what you still owe.')
        ->assertSee($this->credit['purchaseNo'])->assertSee('Makola Depot')->assertDontSee('/purchases/new', false);
});

it('narrows rows and totals together and shows the resolved filters', function () {
    $owner = User::query()->findOrFail($this->ownerId);
    Livewire::withQueryParams(['period' => 'all', 'paid' => 'outstanding'])->actingAs($owner)->test(Index::class)
        ->assertSee($this->credit['purchaseNo'])->assertDontSee($this->paid['purchaseNo'])
        ->assertViewHas('summary', fn (array $s): bool => $s['count'] === 1 && $s['total'] === 10_000 && $s['outstanding'] === 10_000)
        ->assertSeeHtml('<option value="all" selected>');
    Livewire::withQueryParams(['period' => 'all', 'supplier' => (string) $this->other, 'min' => '30'])->actingAs($owner)->test(Index::class)
        ->assertSee($this->paid['purchaseNo'])->assertDontSee($this->credit['purchaseNo'])
        ->assertSeeHtml('<option value="'.$this->other.'" selected>')->assertSeeHtml('value="30.00"')
        ->assertViewHas('summary', fn (array $s): bool => $s['total'] === 4_000 && $s['paid'] === 4_000);
    // The CSV gets the same query, without the page.
    Livewire::withQueryParams(['period' => 'all', 'paid' => 'outstanding', 'page' => '1'])->actingAs($owner)->test(Index::class)
        ->assertSeeHtml('href="/export/list/purchases?period=all&amp;paid=outstanding"');
});

it('records a purchase through the service, with the figures the screen showed', function () {
    signedIn(staff(['purchases' => viewOnly()]))->get('/purchases/new')->assertRedirect('/no-access?area=purchases');
    signedIn($this->ownerId)->get('/purchases/new')->assertOk()->assertSee('Record a delivery. Stock goes up at the price you actually paid.');

    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Create::class)
        ->assertSee('Choose a supplier.')
        ->set('supplierId', (string) $this->supplierId)
        ->set('rows.0.productId', (string) $this->rice)
        // The catalog cost is filled in for the chosen product.
        ->assertSet('rows.0.unitCost', '50.00')
        ->set('rows.0.qty', '3')
        ->assertSee('Save purchase — GHS 150.00')
        ->set('payAmount', '200')
        ->assertSee('You cannot pay more than the purchase total.')
        ->set('payAmount', '50')
        ->assertSee('Still owed to supplier')
        ->call('save')->assertHasNoErrors();
    $saved = $page->get('savedNo');
    expect($saved)->not->toBeNull();
    $page->assertSee("Purchase saved — {$saved}")->assertSet('rows.0.productId', '');

    $row = collect(PurchaseService::listPurchases(['search' => $saved]))->first();
    expect($row['totalMinor'])->toBe(15_000)->and($row['outstandingMinor'])->toBe(10_000)
        ->and(SupplierService::getSupplierBalance($this->supplierId))->toBe(20_000);
});

it('shows the line messages the server would give, and refuses Save without a right', function () {
    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Create::class)
        ->set('rows.0.productId', (string) $this->rice)->set('rows.0.qty', '1.5')
        ->assertSee('is counted in whole numbers')
        ->set('rows.0.qty', '1')->set('rows.0.unitCost', '')
        ->assertSee('Enter what each one cost.')
        ->set('supplierId', (string) $this->supplierId)->call('save')->assertHasErrors('form');
    Livewire::actingAs(User::query()->findOrFail(staff(['purchases' => viewOnly()])))->test(Create::class)->call('save')->assertForbidden();
});

it('shows a purchase with its entry, and voids it with a reason', function () {
    $id = $this->credit['purchaseId'];
    signedIn(staff(['purchases' => viewOnly()]))->get("/purchases/{$id}")->assertOk()
        ->assertSee('Accounting entry')->assertSee('Debits equal credits — this entry balances.')->assertDontSee('Void this purchase');
    $this->get('/purchases/99999')->assertNotFound();

    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $id])->assertSee('Void this purchase');
    $page->set('reason', 'no')->call('void')->assertHasErrors(['reason' => 'Give a reason for voiding this purchase.']);
    $page->set('reason', 'Delivered to the wrong shop')->call('void')->assertHasNoErrors()->assertRedirect("/purchases/{$id}");
    expect(PurchaseService::getPurchase($id)['status'])->toBe('VOIDED')
        ->and(SupplierService::getSupplierBalance($this->supplierId))->toBe(0);
});

it('corrects a purchase: a prefilled copy, and the original voided only when the copy is saved', function () {
    $owner = User::query()->findOrFail($this->ownerId);
    $id = $this->paid['purchaseId'];
    Livewire::actingAs($owner)->test(Show::class, ['id' => (string) $id])->assertSeeHtml('href="/purchases/new?from='.$id.'"');

    // The same supplier, date, line and cash payment, ready to fix; nothing voided yet.
    $form = Livewire::withQueryParams(['from' => (string) $id])->actingAs($owner)->test(Create::class)
        ->assertSet('correctingId', $id)->assertSeeText('Correcting '.$this->paid['purchaseNo'])
        ->assertSet('supplierId', (string) $this->other)->assertSet('businessDate', '2026-08-17')
        ->assertSet('rows.0.productId', (string) $this->oil)->assertSet('rows.0.qty', '2')->assertSet('rows.0.unitCost', '20.00')
        ->assertSet('payAccountId', (string) $this->cash)->assertSet('payAmount', '40.00');
    expect(PurchaseService::getPurchase($id)['status'])->toBe('POSTED');

    // A reason is required, and without one nothing is saved or voided.
    $before = DB::table('purchases')->count();
    $form->set('rows.0.productId', (string) $this->rice)->assertSet('rows.0.unitCost', '20.00')
        ->call('save')->assertHasErrors(['correctReason']);
    expect(DB::table('purchases')->count())->toBe($before)->and(PurchaseService::getPurchase($id)['status'])->toBe('POSTED');

    $form->set('correctReason', 'Wrong stock item chosen')->call('save')->assertHasNoErrors()
        ->assertSee($this->paid['purchaseNo'].' was voided in its place.')->assertSet('correctingId', null);
    $fixed = PurchaseService::getPurchase((int) $form->get('savedId'));
    expect(PurchaseService::getPurchase($id)['status'])->toBe('VOIDED')
        ->and($fixed['items'][0]['productId'])->toBe($this->rice)
        ->and($fixed['totalMinor'])->toBe(4_000)->and($fixed['paidMinor'])->toBe(4_000)
        ->and(SupplierService::getSupplierBalance($this->other))->toBe(0);
    Shop::assertBooksHealthy('after a correction');
});

it('corrects a purchase whose stock has partly sold, checking stock once after the corrected lines', function () {
    $owner = User::query()->findOrFail($this->ownerId);
    $perla = Shop::product($this->actor, 'Perla 500ml', 1_000, 1_500);
    $bought = Shop::purchase($this->actor, $this->supplierId, [[$perla, 150_000, 1_000]]);
    Shop::sell($this->actor, [[$perla, 2_000]], [['paymentAccountId' => $this->cash, 'amount' => 3_000]], ['businessDate' => '2026-08-18']);
    // A plain void cannot take 150 back out when only 148 are left.
    expect(fn () => PurchaseService::voidPurchase($bought['purchaseId'], 'Duplicate item', $this->actor))->toThrow(InsufficientStockError::class);

    // Swapped to another product: Perla would go below zero, so nothing is saved and nothing voided.
    $count = DB::table('purchases')->count();
    Livewire::withQueryParams(['from' => (string) $bought['purchaseId']])->actingAs($owner)->test(Create::class)
        ->set('correctReason', 'Duplicate item')->set('rows.0.productId', (string) $this->rice)
        ->call('save')->assertHasErrors(['form']);
    expect(DB::table('purchases')->count())->toBe($count)
        ->and(PurchaseService::getPurchase($bought['purchaseId'])['status'])->toBe('POSTED')
        ->and(InventoryService::getStockState($perla)->qty)->toBe(148_000);

    // Corrected to 140: 140 in, then 150 out, leaves 138.
    $form = Livewire::withQueryParams(['from' => (string) $bought['purchaseId']])->actingAs($owner)->test(Create::class)
        ->set('correctReason', 'Duplicate item')->set('rows.0.qty', '140')
        ->call('save')->assertHasNoErrors();
    expect(PurchaseService::getPurchase($bought['purchaseId'])['status'])->toBe('VOIDED')
        ->and(PurchaseService::getPurchase((int) $form->get('savedId'))['totalMinor'])->toBe(140_000)
        ->and(InventoryService::getStockState($perla)->qty)->toBe(138_000)
        ->and(SupplierService::getSupplierBalance($this->supplierId))->toBe(10_000 + 140_000);
    Shop::assertBooksHealthy('after correcting a partly sold delivery');
});

it('needs the right to void before a correction replaces a purchase', function () {
    $buyer = User::query()->findOrFail(staff(['purchases' => ['canView' => true, 'canCreate' => true, 'canEdit' => false, 'canVoid' => false]], 'efua'));
    Livewire::withQueryParams(['from' => (string) $this->credit['purchaseId']])->actingAs($buyer)->test(Create::class)
        ->set('correctReason', 'Wrong item')->call('save')->assertForbidden();
    expect(PurchaseService::getPurchase($this->credit['purchaseId'])['status'])->toBe('POSTED');
});

it('returns goods to the supplier, reducing what is owed', function () {
    $id = $this->credit['purchaseId'];
    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $id])
        ->assertSee('Return goods to this supplier');
    $page->call('recordReturn')->assertHasErrors(['returnForm' => 'Enter a quantity for at least one item.']);
    $item = PurchaseService::getPurchase($id)['items'][0]['id'];
    $page->set("returnQty.{$item}", '1')->assertSee('Value of goods being returned: GHS 50.00')
        ->call('recordReturn')->assertHasNoErrors();
    expect(SupplierService::getSupplierBalance($this->supplierId))->toBe(5_000);
});

it('refuses the void and return actions without their rights', function () {
    $viewer = User::query()->findOrFail(staff(['purchases' => viewOnly()]));
    Livewire::actingAs($viewer)->test(Show::class, ['id' => (string) $this->credit['purchaseId']])->set('reason', 'Not mine')->call('void')->assertForbidden();
    Livewire::actingAs($viewer)->test(Show::class, ['id' => (string) $this->credit['purchaseId']])->call('recordReturn')->assertForbidden();
});

// protects: a purchase can be recorded for any active product, however big the catalogue, and not for an archived one.
// fails_when: the product list stops at the first 500 by name, so a product past it is missing and its catalog cost is not filled in; or it offers archived products.
// no_claim: the filler products are written straight to the table; how they are created is covered elsewhere.
it('offers every active product past the first 500, at its catalog cost', function () {
    $now = now();
    $rows = [];
    foreach (range(1, 510) as $n) {
        $rows[] = ['name' => sprintf('Aa filler %03d', $n), 'unit' => 'pcs', 'track_inventory' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('products')->insert($chunk);
    }
    $last = Shop::product($this->actor, 'Zz cement', 6_000, 8_000);
    CatalogService::setProductActive(Shop::product($this->actor, 'Zz archived', 1_000, 2_000), false, $this->actor);

    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Create::class)
        ->assertSeeHtml('<option value="'.$last.'">Zz cement')->assertDontSee('Zz archived')
        ->set('rows.0.productId', (string) $last)
        ->assertSet('rows.0.unitCost', '60.00');
});

// protects: a purchase can be recorded from any active supplier, however many there are, with what the shop owes each.
// fails_when: the supplier list stops at the first 200 by name, so a supplier past it cannot be picked; it offers archived suppliers; or the owed figure is lost.
// no_claim: the filler suppliers are written straight to the table; how they are created is covered elsewhere.
it('offers every active supplier past the first 200, with what is owed', function () {
    $now = now();
    $rows = [];
    foreach (range(1, 210) as $n) {
        $rows[] = ['name' => sprintf('Aa filler %03d', $n), 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
    }
    DB::table('suppliers')->insert($rows);
    $last = Shop::supplier($this->actor, 'Zz Depot');
    Shop::purchase($this->actor, $last, [[$this->rice, 2_000, 5_000]]);
    SupplierService::setSupplierActive(Shop::supplier($this->actor, 'Zz archived'), false, $this->actor);

    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Create::class)
        ->assertSeeHtml('<option value="'.$last.'">Zz Depot — owed 100.00</option>')
        ->assertSeeHtml('<option value="'.$this->other.'">Kumasi Wholesale</option>')
        ->assertDontSee('Zz archived');
});

// protects: editing a purchase keeps its own supplier on screen after that supplier is archived, so the payable is not moved by mistake.
// fails_when: the edit form lists only active suppliers, so the select falls back to "Choose a supplier…"; the archived supplier drops out once another is picked; or a correction (a new purchase) offers the archived supplier.
// no_claim: saving the edit with an archived supplier is covered by the PurchaseService tests.
it('keeps the archived supplier of a purchase being edited in the supplier list', function () {
    SupplierService::setSupplierActive($this->other, false, $this->actor);
    $owner = User::query()->findOrFail($this->ownerId);

    Livewire::actingAs($owner)->test(Create::class, ['id' => (string) $this->paid['purchaseId']])
        ->assertSet('supplierId', (string) $this->other)
        ->assertSeeHtml('<option value="'.$this->other.'">Kumasi Wholesale</option>')
        // Picking another supplier, or none, must not lose the way back.
        ->set('supplierId', (string) $this->supplierId)->assertSeeHtml('<option value="'.$this->other.'">Kumasi Wholesale</option>')
        ->set('supplierId', '')->assertSeeHtml('<option value="'.$this->other.'">Kumasi Wholesale</option>');
    Livewire::withQueryParams(['from' => (string) $this->paid['purchaseId']])->actingAs($owner)->test(Create::class)
        ->assertDontSee('Kumasi Wholesale');
});
