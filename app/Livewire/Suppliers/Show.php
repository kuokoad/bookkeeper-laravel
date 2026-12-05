<?php

declare(strict_types=1);

namespace App\Livewire\Suppliers;

use App\Auth\Principal;
use App\Domain\Errors\DomainError;
use App\Domain\Errors\NotFoundError;
use App\Domain\Money;
use App\Services\PaymentAccountService;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\SupplierPaymentService;
use App\Services\SupplierService;
use App\Support\Clock;
use App\Support\Filters\Filters;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The old suppliers/[id]/page.tsx: what you owe one supplier, their
 * purchases and payments, paying them (oldest delivery first) and voiding a
 * payment in its row.
 */
#[Title('Supplier')]
final class Show extends Component
{
    #[Locked]
    public int $supplierId;

    public string $businessDate = '';

    public string $openingDate = '';

    public string $openingAmount = '';

    public string $paymentAccountId = '';

    public string $amount = '';

    public string $reference = '';

    /** @var array<int|string, string> payment id => typed reason */
    public array $voidReasons = [];

    private const PAYMENTS_PAGE_SIZE = 100;

    private const PURCHASES_PAGE_SIZE = 100;

    /** Which page of payments is on screen, newest first: past the newest 100 they can still be found and voided. In the address, so Back returns to it. Read it through Filters::pageFromUrl (the address can hold anything); never history: true, whose Back would set this locked page and throw. */
    #[Locked]
    #[Url(except: 1)]
    public mixed $paymentsPage = 1;

    /** Which page of purchases is on screen, newest first: past the newest 100 they can still be found. In the address, so Back returns to it. Read it through Filters::pageFromUrl (the address can hold anything); never history: true, whose Back would set this locked page and throw. */
    #[Locked]
    #[Url(except: 1)]
    public mixed $purchasesPage = 1;

    public function olderPurchases(): void
    {
        $this->purchasesPage = Filters::pageFromUrl($this->purchasesPage) + 1;
    }

    public function newerPurchases(): void
    {
        $this->purchasesPage = max(1, Filters::pageFromUrl($this->purchasesPage) - 1);
    }

    public function olderPayments(): void
    {
        $this->paymentsPage = Filters::pageFromUrl($this->paymentsPage) + 1;
    }

    public function newerPayments(): void
    {
        $this->paymentsPage = max(1, Filters::pageFromUrl($this->paymentsPage) - 1);
    }

    public function mount(string $id): void
    {
        try {
            SupplierService::getSupplier((int) $id);
        } catch (NotFoundError) {
            abort(404);
        }
        $this->supplierId = (int) $id;
        $this->businessDate = Clock::today();
        $this->openingDate = $this->businessDate;
        $accounts = PaymentAccountService::listPaymentAccounts();
        $default = collect($accounts)->firstWhere('isDefault', true) ?? ($accounts[0] ?? null);
        $this->paymentAccountId = $default === null ? '' : (string) $default['id'];
    }

    public function recordOpeningDebt(): void
    {
        $this->authorize('suppliers.edit');
        $this->resetErrorBag();
        try {
            SupplierService::recordOpeningDebt($this->supplierId, Money::parse($this->openingAmount), $this->openingDate, Principal::load((int) auth()->id())->actor());
        } catch (DomainError $e) {
            $this->addError('opening', $e->userMessage);

            return;
        }
        session()->flash('status', 'Opening debt recorded.');
        $this->redirect(Filters::withPages("/suppliers/{$this->supplierId}", ['purchasesPage' => $this->purchasesPage, 'paymentsPage' => $this->paymentsPage]));
    }

    public function pay(): void
    {
        $this->authorize('suppliers.create');
        $this->resetErrorBag();
        if (! Filters::isValidBusinessDate($this->businessDate)) {
            $this->addError('businessDate', 'Enter a valid date.');
        }
        if (trim($this->amount) === '') {
            $this->addError('amount', 'Enter an amount.');
        }
        if (mb_strlen(trim($this->reference)) > 80) {
            $this->addError('reference', 'The reference must not be greater than 80 characters.');
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        try {
            $amount = Money::parse($this->amount);
        } catch (DomainError $e) {
            $this->addError('amount', $e->userMessage);

            return;
        }

        try {
            SupplierPaymentService::recordSupplierPayment([
                'supplierId' => $this->supplierId,
                'businessDate' => $this->businessDate,
                'paymentAccountId' => (int) $this->paymentAccountId,
                'amount' => $amount,
                'reference' => trim($this->reference) === '' ? null : trim($this->reference),
            ], Principal::load((int) auth()->id())->actor());
        } catch (DomainError $e) {
            $this->addError('form', $e->userMessage);

            return;
        }

        session()->flash('status', 'Payment recorded. What you owe and your account balance were both updated.');
        $this->redirect(Filters::withPages("/suppliers/{$this->supplierId}", ['purchasesPage' => $this->purchasesPage, 'paymentsPage' => $this->paymentsPage]));
    }

    public function voidPayment(int $paymentId): void
    {
        $this->authorize('suppliers.void');
        $this->resetErrorBag();
        $reason = trim((string) ($this->voidReasons[$paymentId] ?? ''));
        if (mb_strlen($reason) < 3) {
            $this->addError("void.{$paymentId}", 'Give a reason for voiding this payment.');

            return;
        }
        // Only this supplier's payments are offered; anything else is refused, not voided.
        $ours = SupplierPaymentService::paymentBelongsToSupplier($paymentId, $this->supplierId);
        if (! $ours) {
            $this->addError("void.{$paymentId}", 'That payment could not be found.');

            return;
        }
        try {
            SupplierPaymentService::voidSupplierPayment($paymentId, $reason, Principal::load((int) auth()->id())->actor());
        } catch (DomainError $e) {
            $this->addError("void.{$paymentId}", $e->userMessage);

            return;
        }

        session()->flash('status', 'Payment voided. The debt has been restored.');
        $this->redirect(Filters::withPages("/suppliers/{$this->supplierId}", ['purchasesPage' => $this->purchasesPage, 'paymentsPage' => $this->paymentsPage]));
    }

    public function render(): View
    {
        $supplier = SupplierService::getSupplier($this->supplierId);
        $purchasesTotal = PurchaseService::countPurchases(['supplierId' => $this->supplierId]);
        $this->purchasesPage = Filters::clampPage(Filters::pageFromUrl($this->purchasesPage), $purchasesTotal, self::PURCHASES_PAGE_SIZE);
        $purchases = PurchaseService::listPurchases(['supplierId' => $this->supplierId, 'limit' => self::PURCHASES_PAGE_SIZE, 'offset' => ($this->purchasesPage - 1) * self::PURCHASES_PAGE_SIZE]);
        $paymentsTotal = SupplierPaymentService::countSupplierPayments($this->supplierId);
        $this->paymentsPage = Filters::clampPage(Filters::pageFromUrl($this->paymentsPage), $paymentsTotal, self::PAYMENTS_PAGE_SIZE);
        $payments = SupplierPaymentService::listSupplierPayments($this->supplierId, self::PAYMENTS_PAGE_SIZE, ($this->paymentsPage - 1) * self::PAYMENTS_PAGE_SIZE);

        return view('livewire.suppliers.show', [
            'supplier' => $supplier,
            'currency' => SettingsService::get()->currency_code ?? 'GHS',
            'opening' => SupplierService::openingDebts($this->supplierId)->first(),
            'purchases' => $purchases,
            'purchasesTotal' => $purchasesTotal,
            'purchasesList' => ['page' => $this->purchasesPage, 'pageSize' => self::PURCHASES_PAGE_SIZE],
            'payments' => $payments,
            'paymentsTotal' => $paymentsTotal,
            'paymentsList' => ['page' => $this->paymentsPage, 'pageSize' => self::PAYMENTS_PAGE_SIZE],
            ...SupplierService::getActivityTotals($this->supplierId),
            'accounts' => PaymentAccountService::listPaymentAccounts(),
        ])->title($supplier['name']);
    }
}
