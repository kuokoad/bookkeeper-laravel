<?php

declare(strict_types=1);

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Errors\ConflictError;
use App\Domain\Errors\ValidationError;
use App\Livewire\Suppliers\Form;
use App\Livewire\Suppliers\Index;
use App\Livewire\Suppliers\Show;
use App\Models\User;
use App\Services\Actor;
use App\Services\PeriodLockService;
use App\Services\PurchaseService;
use App\Services\Reporting\LedgerService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierService;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\Shop;

beforeEach(function () {
    $this->ownerId = owner();
    $this->actor = new Actor($this->ownerId, 'kwame');
    $this->cash = Shop::paymentAccount('CASH');
    $this->supplierId = Shop::supplier($this->actor, 'Makola Depot', ['phone' => '0244000000']);
    $this->other = Shop::supplier($this->actor, 'Kumasi Wholesale');
    $product = Shop::product($this->actor, 'Rice 5kg', 5_000, 8_000);
    // GHS 100.00 on credit from Makola Depot.
    Shop::purchase($this->actor, $this->supplierId, [[$product, 2_000, 5_000]]);
});

it('lists suppliers for somebody with the right and refuses everyone else', function () {
    $this->get('/suppliers')->assertRedirect('/login');
    signedIn(staff(['products' => viewOnly()]))->get('/suppliers')->assertRedirect('/no-access?area=suppliers');
    signedIn(staff(['suppliers' => viewOnly()], 'efua'))->get('/suppliers')->assertOk()
        ->assertSee('Who you buy from, and what you owe them.')->assertSee('Makola Depot')->assertSee('GHS 100.00')
        ->assertDontSee('Add supplier');
});

it('filters by balance and shows the resolved filter values', function () {
    Livewire::withQueryParams(['balance' => 'owing', 'q' => 'depot'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Index::class)
        ->assertSee('Makola Depot')->assertDontSee('Kumasi Wholesale')
        ->assertSeeHtml('<option value="owing" selected>')->assertSeeHtml('value="depot"');
    // A junk value resolves to "any balance", and the control says so.
    Livewire::withQueryParams(['balance' => 'junk'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Index::class)
        ->assertSee('Kumasi Wholesale')->assertDontSeeHtml('<option value="owing" selected>');
});

it('passes the same filters to the CSV button', function () {
    Livewire::withQueryParams(['balance' => 'owing', 'page' => '1'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Index::class)
        ->assertSeeHtml('href="/export/list/suppliers?balance=owing"');
});

it('adds a supplier through the service and shows its validation message', function () {
    signedIn(staff(['suppliers' => viewOnly()]))->get('/suppliers/new')->assertRedirect('/no-access?area=suppliers');
    signedIn($this->ownerId)->get('/suppliers/new')->assertOk()->assertSee('Someone you buy stock from.');

    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Form::class)
        ->set('name', '  ')->call('save')->assertHasErrors(['name' => 'Enter the supplier’s name.']);
    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Form::class)
        ->set('name', 'Tema Traders')->set('phone', '0201234567')->call('save')
        ->assertHasNoErrors()->assertRedirect();
    expect(collect(SupplierService::listSuppliers(['search' => 'Tema']))->pluck('phone')->all())->toBe(['0201234567']);
});

it('refuses the save action without the right', function () {
    Livewire::actingAs(User::query()->findOrFail(staff(['suppliers' => viewOnly()])))->test(Form::class)
        ->set('name', 'Sneaky')->call('save')->assertForbidden();
    Livewire::actingAs(User::query()->findOrFail(staff(['suppliers' => ['canView' => true, 'canCreate' => true, 'canEdit' => false, 'canVoid' => false]], 'yaw')))
        ->test(Form::class, ['id' => (string) $this->supplierId])->call('save')->assertForbidden();
});

it('edits a supplier', function () {
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}/edit")->assertOk()->assertSee('Edit supplier');
    $this->get('/suppliers/99999/edit')->assertNotFound();
    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Form::class, ['id' => (string) $this->supplierId])
        ->assertSet('name', 'Makola Depot')->set('name', 'Makola Depot Ltd')->call('save')->assertHasNoErrors();
    expect(SupplierService::getSupplier($this->supplierId)['name'])->toBe('Makola Depot Ltd');
});

it('shows a supplier and pays what is owed', function () {
    signedIn(staff(['suppliers' => viewOnly()]))->get("/suppliers/{$this->supplierId}")->assertOk()
        ->assertSee('You currently owe')->assertSee('GHS 100.00')->assertDontSee('Pay this supplier');

    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])->assertSee('Pay this supplier');
    $page->set('amount', '')->call('pay')->assertHasErrors(['amount' => 'Enter an amount.']);
    $page->set('amount', 'abc')->call('pay')->assertHasErrors('amount');
    $page->set('amount', '500')->call('pay')->assertHasErrors('form');
    $page->set('amount', '40.00')->call('pay')->assertHasNoErrors()->assertRedirect("/suppliers/{$this->supplierId}");

    expect(SupplierService::getSupplierBalance($this->supplierId))->toBe(6_000);
});

it('refuses paying and voiding without the right', function () {
    $viewer = User::query()->findOrFail(staff(['suppliers' => viewOnly()]));
    Livewire::actingAs($viewer)->test(Show::class, ['id' => (string) $this->supplierId])->set('amount', '10')->call('pay')->assertForbidden();
    Livewire::actingAs($viewer)->test(Show::class, ['id' => (string) $this->supplierId])->call('voidPayment', 1)->assertForbidden();
});

it('voids a payment with a reason and restores the debt', function () {
    $payment = SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 3_000], $this->actor);
    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId]);
    $page->call('voidPayment', $payment['paymentId'])->assertHasErrors(["void.{$payment['paymentId']}" => 'Give a reason for voiding this payment.']);
    $page->set("voidReasons.{$payment['paymentId']}", 'Paid the wrong supplier')->call('voidPayment', $payment['paymentId'])->assertHasNoErrors();

    expect(SupplierService::getSupplierBalance($this->supplierId))->toBe(10_000);
});

it('checks payment ownership with one query, so a payment of any age can be voided but not one of another supplier', function () {
    $payment = SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 3_000], $this->actor);
    expect(SupplierPaymentService::paymentBelongsToSupplier($payment['paymentId'], $this->supplierId))->toBeTrue()
        ->and(SupplierPaymentService::paymentBelongsToSupplier($payment['paymentId'], $this->other))->toBeFalse();

    Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->other])
        ->set("voidReasons.{$payment['paymentId']}", 'Paid the wrong supplier')->call('voidPayment', $payment['paymentId'])
        ->assertHasErrors(["void.{$payment['paymentId']}" => 'That payment could not be found.']);
    expect(SupplierService::getSupplierBalance($this->supplierId))->toBe(7_000);
});

it('carries opening debt through payment, historical ageing and payment void', function () {
    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->other]);
    $equityBefore = Shop::balance(ChartOfAccounts::OPENING_BALANCE_EQUITY);
    $page->set('openingDate', '2025-01-01')->set('openingAmount', '1000.00')->call('recordOpeningDebt')->assertHasNoErrors();
    expect(SupplierService::getSupplierBalance($this->other))->toBe(100_000);
    expect(Shop::balance(ChartOfAccounts::OPENING_BALANCE_EQUITY))->toBe($equityBefore - 100_000)
        ->and(Shop::trialBalanced())->toBeTrue();
    signedIn($this->ownerId)->get('/accounting/payables')->assertOk()->assertSee('Includes opening debt of');
    $age = fn (string $date) => collect(LedgerService::getPayablesAgeing($date))->firstWhere('partyId', $this->other)['total'] ?? 0;
    expect(fn () => SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2024-12-31', 'paymentAccountId' => $this->cash, 'amount' => 30_000], $this->actor))->toThrow(ValidationError::class);
    $payment = SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-02', 'paymentAccountId' => $this->cash, 'amount' => 30_000], $this->actor);
    expect(SupplierService::getSupplierBalance($this->other))->toBe(70_000)
        ->and($age('2024-12-31'))->toBe(0)->and($age('2025-01-01'))->toBe(100_000)->and($age('2025-01-02'))->toBe(70_000)
        ->and(SupplierService::getActivityTotals($this->other)['totalBought'])->toBe(0);
    SupplierPaymentService::voidSupplierPayment($payment['paymentId'], 'Wrong account', $this->actor);
    expect($age('2025-01-02'))->toBe(70_000)->and($age(Clock::today()))->toBe(100_000);
    $page->call('recordOpeningDebt')->assertHasErrors('opening');
    expect(SupplierService::getSupplierBalance($this->other))->toBe(100_000);
});

it('applies one supplier payment to opening debt and purchases in date order', function () {
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-01', $this->actor);
    $older = Shop::purchase($this->actor, $this->other, [[$product, 1_000, 1_000]], [], ['businessDate' => '2025-01-02']);
    $later = Shop::purchase($this->actor, $this->other, [[$product, 1_000, 1_000]], [], ['businessDate' => '2025-01-03']);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-04', 'paymentAccountId' => $this->cash, 'amount' => 6_500], $this->actor);
    expect(PurchaseService::getPurchaseOutstanding($older['purchaseId']))->toBe(0)
        ->and(PurchaseService::getPurchaseOutstanding($later['purchaseId']))->toBe(500)
        ->and((int) SupplierService::openingDebts($this->other)->first()->outstanding)->toBe(0)
        ->and(SupplierService::getSupplierBalance($this->other))->toBe(500);
});

it('lands back on the payments page you were on after entering opening debt, not page 1', function () {
    // A GHS 1.01 purchase settled by 101 one-pesewa payments: a second page of payments and nothing owed, so opening debt is allowed.
    Shop::purchase($this->actor, $this->other, [[Shop::product($this->actor, 'Salt', 100, 150), 1_000, 101]]);
    for ($i = 0; $i < 101; $i++) {
        SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 1], $this->actor);
    }

    Livewire::withQueryParams(['paymentsPage' => '2'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->other])
        ->assertSee('Showing 101–101 of 101 payments')
        ->set('openingDate', '2025-01-01')->set('openingAmount', '10.00')->call('recordOpeningDebt')->assertHasNoErrors()
        ->assertRedirect("/suppliers/{$this->other}?paymentsPage=2");
    expect(SupplierService::getSupplierBalance($this->other))->toBe(1_000);
});

it('refuses unauthorized, future and nonpositive supplier opening debt', function () {
    $viewer = User::query()->findOrFail(staff(['suppliers' => viewOnly()]));
    Livewire::actingAs($viewer)->test(Show::class, ['id' => (string) $this->other])->assertDontSee('Record opening debt')->call('recordOpeningDebt')->assertForbidden();
    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->other]);
    $page->set('openingDate', '2099-01-01')->set('openingAmount', '10')->call('recordOpeningDebt')->assertHasErrors('opening');
    $page->set('openingDate', Clock::today())->set('openingAmount', '-1')->call('recordOpeningDebt')->assertHasErrors('opening');
    PeriodLockService::setLock('2025-01-31', $this->actor);
    $page->set('openingDate', '2025-01-01')->set('openingAmount', '10')->call('recordOpeningDebt')->assertHasErrors('opening');
    expect(SupplierService::openingDebts($this->other))->toBeEmpty()->and(SupplierService::getSupplierBalance($this->other))->toBe(0);
});

it('refuses a second opening debt for the same supplier', function () {
    SupplierService::recordOpeningDebt($this->other, 100_000, '2025-01-01', $this->actor);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 50_000, '2025-01-01', $this->actor))->toThrow(ConflictError::class, 'already been entered');
    expect(SupplierService::getSupplierBalance($this->other))->toBe(100_000)
        ->and(DB::table('journal_entries')->where('source_type', 'OPENING_BALANCE')->where('source_id', $this->other)->count())->toBe(1);
});

it('refuses to roll back the opening debt migration while a debt is recorded', function () {
    SupplierService::recordOpeningDebt($this->other, 100_000, '2025-01-01', $this->actor);
    $migration = require database_path('migrations/2026_11_27_000100_add_supplier_opening_debt.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'opening debts are recorded');
    // The link column is gone (2026_11_30_000100): the journal entry alone records the debt.
    expect(Schema::hasColumn('suppliers', 'opening_entry_id'))->toBeFalse()
        ->and(Schema::hasColumn('supplier_payments', 'opening_paid_minor'))->toBeTrue()
        ->and(SupplierService::openingDebts($this->other))->toHaveCount(1)
        ->and(SupplierService::getSupplierBalance($this->other))->toBe(100_000);
});

it('agrees with each supplier balance: ageing as of today equals the A/P balance, with opening debt and payments', function () {
    SupplierService::recordOpeningDebt($this->other, 100_000, '2025-01-01', $this->actor);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-02', 'paymentAccountId' => $this->cash, 'amount' => 30_000], $this->actor);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 4_000], $this->actor);

    expect(LedgerService::payablesAgeingMismatches())->toBe([])
        ->and(SupplierService::getSupplierBalance($this->other))->toBe(70_000)
        ->and(SupplierService::getSupplierBalance($this->supplierId))->toBe(6_000);
});

it('reports a supplier whose ageing disagrees with the balance, on the accounting page too', function () {
    $paid = SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 4_000], $this->actor);
    // Tamper directly: the GHS 40.00 payment now claims to have settled GHS 60.00 of the purchase.
    DB::table('supplier_payment_allocations')->where('payment_id', $paid['paymentId'])->update(['amount_minor' => 6_000]);

    expect(LedgerService::payablesAgeingMismatches())->toBe([
        ['partyId' => $this->supplierId, 'aged' => 4_000, 'credit' => 0, 'balance' => 6_000],
    ]);
    signedIn($this->ownerId)->get('/accounting')->assertOk()->assertSee('supplier ageing does not match supplier balances (1 supplier)');
});

it('counts a payment no document took as credit, not as a mismatch', function () {
    SupplierService::recordOpeningDebt($this->other, 100_000, '2025-01-01', $this->actor);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-02', 'paymentAccountId' => $this->cash, 'amount' => 30_000], $this->actor);
    // The ledger cannot tell a payment meant for the opening debt from one paid in advance: both are credit.
    DB::table('supplier_payments')->where('supplier_id', $this->other)->update(['opening_paid_minor' => 0]);

    expect(LedgerService::payablesAgeingMismatches())->toBe([]);
});

it('refuses a payment that predates the opening debt, even when overpayment is allowed', function () {
    SupplierService::recordOpeningDebt($this->other, 100_000, '2025-01-01', $this->actor);
    DB::table('business_settings')->where('id', 1)->update(['allow_overpayment' => true]);

    expect(fn () => SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2024-12-31', 'paymentAccountId' => $this->cash, 'amount' => 30_000], $this->actor))
        ->toThrow(ValidationError::class, 'predates the opening debt');
    expect(SupplierService::getSupplierBalance($this->other))->toBe(100_000);
});

it('refuses opening debt dated on or after a purchase or payment of the supplier', function () {
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    Shop::purchase($this->actor, $this->other, [[$product, 1_000, 1_000]], [], ['businessDate' => '2025-01-05']);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-05', $this->actor))
        ->toThrow(ConflictError::class, "Opening debt must be dated before Kumasi Wholesale's first purchase or payment, on 05 Jan 2025.");
    expect(SupplierService::openingDebts($this->other))->toBeEmpty();
});

it('refuses opening debt for a supplier who already owes money, so the same debt is not counted twice, and says to pay first', function () {
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    Shop::purchase($this->actor, $this->other, [[$product, 1_000, 1_000]], [], ['businessDate' => '2025-01-05']);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-01', $this->actor))
        ->toThrow(ConflictError::class, 'You owe Kumasi Wholesale GHS 10.00 for what is recorded here. Pay that first, then enter the opening debt.');
    expect(SupplierService::getSupplierBalance($this->other))->toBe(1_000);
});

it('refuses opening debt while a supplier holds a credit, and says how to clear it', function () {
    DB::table('business_settings')->where('id', 1)->update(['allow_overpayment' => true]);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-05', 'paymentAccountId' => $this->cash, 'amount' => 2_000], $this->actor);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-01', $this->actor))
        ->toThrow(ConflictError::class, 'Kumasi Wholesale holds a credit of GHS 20.00 here. Void that payment, enter the opening debt, then record the payment again.');
    expect(SupplierService::openingDebts($this->other))->toBeEmpty();
});

it('says when the books lock leaves no date open for opening debt', function () {
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    Shop::purchase($this->actor, $this->other, [[$product, 1_000, 1_000]], [], ['businessDate' => '2025-01-05']);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-06', 'paymentAccountId' => $this->cash, 'amount' => 1_000], $this->actor);
    DB::table('business_settings')->where('id', 1)->update(['books_locked_before' => '2025-01-10']);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-01', $this->actor))
        ->toThrow(ConflictError::class, "The books are closed up to 10 Jan 2025, and opening debt must be dated before Kumasi Wholesale's first purchase or payment on 05 Jan 2025, so no date is open. Ask the owner to move the lock back before 05 Jan 2025.");
    expect(SupplierService::openingDebts($this->other))->toBeEmpty();
});

it('refuses opening debt for an archived supplier, and says why', function () {
    SupplierService::setSupplierActive($this->other, false, $this->actor);

    expect(fn () => SupplierService::recordOpeningDebt($this->other, 5_000, '2025-01-01', $this->actor))->toThrow(ConflictError::class, 'is archived');
});

it('does not report an overpaid supplier, before or after their next delivery', function () {
    SupplierService::recordOpeningDebt($this->other, 10_000, '2025-01-01', $this->actor);
    DB::table('business_settings')->where('id', 1)->update(['allow_overpayment' => true]);
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 20_000], $this->actor);

    expect(SupplierService::getSupplierBalance($this->other))->toBe(-10_000)
        ->and(LedgerService::payablesAgeingMismatches())->toBe([]);

    // GHS 50.00 delivered against the GHS 100.00 credit: ageing shows the purchase, the credit covers it.
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    Shop::purchase($this->actor, $this->other, [[$product, 5_000, 1_000]]);
    expect(SupplierService::getSupplierBalance($this->other))->toBe(-5_000)
        ->and(LedgerService::payablesAgeingMismatches())->toBe([]);
});

it('puts the part of a payment its allocations leave over toward the opening debt', function () {
    $product = Shop::product($this->actor, 'Beans', 1_000, 1_200);
    SupplierService::recordOpeningDebt($this->other, 10_000, '2025-01-01', $this->actor);
    $purchase = Shop::purchase($this->actor, $this->other, [[$product, 5_000, 1_000]], [], ['businessDate' => '2025-01-02']);
    // GHS 80.00 paid, GHS 50.00 of it named against the purchase: the other GHS 30.00 settles opening debt.
    SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->other, 'businessDate' => '2025-01-03', 'paymentAccountId' => $this->cash, 'amount' => 8_000,
        'allocations' => [['purchaseId' => $purchase['purchaseId'], 'amount' => 5_000]]], $this->actor);

    expect(PurchaseService::getPurchaseOutstanding($purchase['purchaseId']))->toBe(0)
        ->and((int) SupplierService::openingDebts($this->other)->first()->outstanding)->toBe(7_000)
        ->and(SupplierService::getSupplierBalance($this->other))->toBe(7_000)
        ->and(LedgerService::payablesAgeingMismatches())->toBe([]);
});

it('prints a supplier statement with a running balance for somebody with the right', function () {
    $purchaseNo = DB::table('purchases')->where('supplier_id', $this->supplierId)->value('purchase_no');
    SupplierPaymentService::recordSupplierPayment([
        'supplierId' => $this->supplierId, 'businessDate' => '2026-08-20', 'paymentAccountId' => $this->cash, 'amount' => 4_000,
    ], $this->actor);

    signedIn(staff(['suppliers' => viewOnly()], 'efua'))->get("/suppliers/{$this->supplierId}/statement?from=2026-08-01&to=2026-08-31")->assertOk()
        ->assertSee('Supplier statement')->assertSee('Makola Depot')
        ->assertSeeInOrder(['Owed at the start', "{$purchaseNo} on credit", '100.00', 'settles debt', '40.00', '60.00', 'Owed at the end', 'GHS 60.00'])
        ->assertDontSee('Kumasi Wholesale');
    // From the day after the purchase: it is in the opening figure, not a line.
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}/statement?from=2026-08-18&to=2026-08-31")->assertOk()
        ->assertSeeInOrder(['Owed at the start', '100.00', 'settles debt'])->assertDontSee("{$purchaseNo} on credit");
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}")->assertSee("/suppliers/{$this->supplierId}/statement");
});

it('resolves the statement dates it was given and refuses everyone else', function () {
    $today = Clock::today();
    // Ends the wrong way round are swapped; an end after today stops at today; junk is ignored.
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}/statement?from=2026-08-31&to=2026-08-01")
        ->assertSeeHtml('value="2026-08-01"')->assertSeeHtml('value="2026-08-31"');
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}/statement?from=2026-08-01&to=2999-01-01")
        ->assertSeeHtml('value="'.$today.'"');
    signedIn($this->ownerId)->get("/suppliers/{$this->supplierId}/statement?from=junk")->assertOk()
        ->assertSeeHtml('value="'.$today.'"');

    signedIn(staff(['products' => viewOnly()], 'kofi'))->get("/suppliers/{$this->supplierId}/statement")->assertRedirect('/no-access?area=suppliers');
    signedIn($this->ownerId)->get('/suppliers/999999/statement')->assertNotFound();
});

it('pages through every payment to a supplier, so one past the newest 100 can still be found and voided', function () {
    for ($i = 0; $i < 101; $i++) {
        SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 1], $this->actor);
    }
    $oldest = DB::table('supplier_payments')->orderBy('id')->first();

    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])
        ->assertSee('Showing 1–100 of 101 payments')->assertDontSee($oldest->payment_no);
    // Older past the end stays on the last page; Newer past the start stays on the first.
    $page->call('olderPayments')->call('olderPayments')->assertSee('Showing 101–101 of 101 payments')
        ->call('newerPayments')->call('newerPayments')->assertSee('Showing 1–100 of 101 payments');
    $page->call('olderPayments')->assertSee('Showing 101–101 of 101 payments')->assertSee($oldest->payment_no)
        ->set("voidReasons.{$oldest->id}", 'Entered twice')->call('voidPayment', $oldest->id)->assertHasNoErrors()
        // Voiding lands back on the page the payment was on, not page 1.
        ->assertRedirect("/suppliers/{$this->supplierId}?paymentsPage=2");
    expect(DB::table('supplier_payments')->where('id', $oldest->id)->value('status'))->toBe('VOIDED');
    Livewire::withQueryParams(['paymentsPage' => '2'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])
        ->assertSee('Showing 101–101 of 101 payments')->assertSee($oldest->payment_no)
        ->call('newerPayments')->assertSee('Showing 1–100 of 101 payments');
    foreach (['999' => '101–101', 'abc' => '1–100', '-1' => '1–100'] as $value => $shown) {
        Livewire::withQueryParams(['paymentsPage' => (string) $value])->actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])
            ->assertOk()->assertSee("Showing {$shown} of 101 payments");
    }
});

it('lands back on the payments page you were on after paying a supplier, not page 1', function () {
    for ($i = 0; $i < 101; $i++) {
        SupplierPaymentService::recordSupplierPayment(['supplierId' => $this->supplierId, 'businessDate' => Clock::today(), 'paymentAccountId' => $this->cash, 'amount' => 1], $this->actor);
    }

    Livewire::withQueryParams(['paymentsPage' => '2'])->actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])
        ->assertSee('Showing 101–101 of 101 payments')
        ->set('amount', '1.00')->call('pay')->assertHasNoErrors()
        ->assertRedirect("/suppliers/{$this->supplierId}?paymentsPage=2");
    expect(DB::table('supplier_payments')->count())->toBe(102);
});

it('pages through every purchase from a supplier, so one past the newest 100 can still be opened', function () {
    $product = Shop::product($this->actor, 'Sugar 1kg', 1_000, 1_500);
    for ($i = 0; $i < 100; $i++) {
        Shop::purchase($this->actor, $this->supplierId, [[$product, 1_000, 1_000]]);
    }
    $oldest = DB::table('purchases')->where('supplier_id', $this->supplierId)->orderBy('id')->first();

    $page = Livewire::actingAs(User::query()->findOrFail($this->ownerId))->test(Show::class, ['id' => (string) $this->supplierId])
        ->assertSee('Showing 1–100 of 101 purchases')->assertDontSee("/purchases/{$oldest->id}\"", false);
    expect(fn () => $page->set('purchasesPage', 2))->toThrow(CannotUpdateLockedPropertyException::class);
    $page->call('olderPurchases')->call('olderPurchases')->assertSee('Showing 101–101 of 101 purchases')
        ->assertSee("/purchases/{$oldest->id}\"", false)->assertSee($oldest->purchase_no)
        ->call('newerPurchases')->assertSee('Showing 1–100 of 101 purchases');

    // The page is in the address, so Back from a purchase returns to it; nonsense is page 1.
    $owner = User::query()->findOrFail($this->ownerId);
    Livewire::withQueryParams(['purchasesPage' => '2'])->actingAs($owner)->test(Show::class, ['id' => (string) $this->supplierId])
        ->assertSee('Showing 101–101 of 101 purchases')->assertSee($oldest->purchase_no)
        ->call('newerPurchases')->assertSee('Showing 1–100 of 101 purchases');
    foreach (['abc', '-1', ['2']] as $nonsense) {
        Livewire::withQueryParams(['purchasesPage' => $nonsense])->actingAs($owner)->test(Show::class, ['id' => (string) $this->supplierId])
            ->assertOk()->assertSee('Showing 1–100 of 101 purchases');
    }
});
