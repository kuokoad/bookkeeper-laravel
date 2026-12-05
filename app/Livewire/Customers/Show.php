<?php

declare(strict_types=1);

namespace App\Livewire\Customers;

use App\Auth\Principal;
use App\Domain\Errors\DomainError;
use App\Domain\Errors\NotFoundError;
use App\Domain\Money;
use App\Domain\Sales\SaleDate;
use App\Services\Actor;
use App\Services\CustomerPaymentService;
use App\Services\CustomerService;
use App\Services\PaymentAccountService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Support\Clock;
use App\Support\Filters\Filters;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One customer: the old (app)/customers/[id]/page.tsx, with the receive
 * payment form and voiding a payment from its row. Payments go through
 * CustomerPaymentService, applied to the oldest unpaid sale first.
 */
#[Title('Customer')]
final class Show extends Component
{
    #[Locked]
    public int $customerId;

    /** Names this page's payment form, so a second press after a lost reply is the same payment, not another. */
    #[Locked]
    public string $formToken = '';

    public string $businessDate = '';

    public string $paymentAccountId = '';

    public string $amount = '';

    public string $reference = '';

    /** @var array<int|string, string> reason typed against each payment row */
    public array $voidReasons = [];

    private const PAYMENTS_PAGE_SIZE = 100;

    private const SALES_PAGE_SIZE = 100;

    /** Which page of payments is on screen, newest first: past the newest 100 they can still be found and voided. In the address, so Back returns to it. Read it through Filters::pageFromUrl (the address can hold anything); never history: true, whose Back would set this locked page and throw. */
    #[Locked]
    #[Url(except: 1)]
    public mixed $paymentsPage = 1;

    /** Which page of sales is on screen, newest first: past the newest 100 they can still be found. In the address, so Back returns to it. Read it through Filters::pageFromUrl (the address can hold anything); never history: true, whose Back would set this locked page and throw. */
    #[Locked]
    #[Url(except: 1)]
    public mixed $salesPage = 1;

    public function olderSales(): void
    {
        $this->salesPage = Filters::pageFromUrl($this->salesPage) + 1;
    }

    public function newerSales(): void
    {
        $this->salesPage = max(1, Filters::pageFromUrl($this->salesPage) - 1);
    }

    public function olderPayments(): void
    {
        $this->paymentsPage = Filters::pageFromUrl($this->paymentsPage) + 1;
    }

    public function newerPayments(): void
    {
        $this->paymentsPage = max(1, Filters::pageFromUrl($this->paymentsPage) - 1);
    }

    public function mount(int $id): void
    {
        $this->customerId = $id;
        $this->formToken = bin2hex(random_bytes(8));
        $this->customer();
        $this->businessDate = Clock::today();
        $accounts = PaymentAccountService::listPaymentAccounts();
        $default = collect($accounts)->firstWhere('isDefault', true) ?? $accounts[0] ?? null;
        $this->paymentAccountId = $default === null ? '' : (string) $default['id'];
    }

    private function customer(): array
    {
        try {
            return CustomerService::getCustomer($this->customerId);
        } catch (NotFoundError) {
            abort(404);
        }
    }

    private function actor(): Actor
    {
        return (Principal::load((int) auth()->id()) ?? abort(403))->actor();
    }

    /** "All": the whole balance into the amount box. */
    public function payAll(): void
    {
        $this->amount = Money::toInputString($this->customer()['balance']);
    }

    public function receivePayment(): void
    {
        $this->authorize('customers.create');
        if (! Filters::isValidBusinessDate($this->businessDate)) {
            $this->addError('businessDate', 'Enter a valid date.');

            return;
        }
        if (trim($this->amount) === '') {
            $this->addError('amount', 'Enter an amount.');

            return;
        }
        try {
            $amount = Money::parse($this->amount);
        } catch (DomainError $e) {
            $this->addError('amount', $e->userMessage);

            return;
        }
        $this->validate(['reference' => ['max:80']]);

        try {
            SaleDate::assertAllowed($this->businessDate, Clock::today(), SettingsService::get()->books_locked_before, Gate::allows('customers.edit'), 'payment');
            CustomerPaymentService::recordCustomerPayment([
                'customerId' => $this->customerId,
                'businessDate' => $this->businessDate,
                'paymentAccountId' => (int) $this->paymentAccountId,
                'amount' => $amount,
                'clientRef' => "payment-{$this->formToken}",
                ...(trim($this->reference) !== '' ? ['reference' => trim($this->reference)] : []),
            ], $this->actor());
        } catch (DomainError $e) {
            $this->addError('payment', $e->userMessage);

            return;
        }
        session()->flash('status', 'Payment recorded. Their balance and your cash account were both updated.');
        $this->redirect(Filters::withPages("/customers/{$this->customerId}", ['salesPage' => $this->salesPage, 'paymentsPage' => $this->paymentsPage]));
    }

    public function voidPayment(int $paymentId): void
    {
        $this->authorize('customers.void');
        $reason = trim((string) ($this->voidReasons[$paymentId] ?? ''));
        if (mb_strlen($reason) < 3) {
            $this->addError("voidReasons.{$paymentId}", 'Give a reason for voiding this payment.');

            return;
        }
        // Only this customer's own payments may be voided from this page.
        $mine = CustomerPaymentService::paymentBelongsToCustomer($paymentId, $this->customerId);
        if (! $mine) {
            abort(404);
        }
        try {
            CustomerPaymentService::voidCustomerPayment($paymentId, $reason, $this->actor());
        } catch (DomainError $e) {
            $this->addError("voidReasons.{$paymentId}", $e->userMessage);

            return;
        }
        session()->flash('status', 'Payment voided. The debt has been restored.');
        $this->redirect(Filters::withPages("/customers/{$this->customerId}", ['salesPage' => $this->salesPage, 'paymentsPage' => $this->paymentsPage]));
    }

    public function render(): View
    {
        $customer = $this->customer();
        $salesTotal = SaleService::countSales(['customerId' => $this->customerId]);
        $this->salesPage = Filters::clampPage(Filters::pageFromUrl($this->salesPage), $salesTotal, self::SALES_PAGE_SIZE);
        $sales = SaleService::listSales(['customerId' => $this->customerId, 'limit' => self::SALES_PAGE_SIZE, 'offset' => ($this->salesPage - 1) * self::SALES_PAGE_SIZE]);
        $paymentsTotal = CustomerPaymentService::countCustomerPayments($this->customerId);
        $this->paymentsPage = Filters::clampPage(Filters::pageFromUrl($this->paymentsPage), $paymentsTotal, self::PAYMENTS_PAGE_SIZE);
        $payments = CustomerPaymentService::listCustomerPayments($this->customerId, self::PAYMENTS_PAGE_SIZE, ($this->paymentsPage - 1) * self::PAYMENTS_PAGE_SIZE);

        return view('livewire.customers.show', [
            'customer' => $customer,
            'currency' => SettingsService::get()->currency_code ?? 'GHS',
            'sales' => $sales,
            'salesTotal' => $salesTotal,
            'salesList' => ['page' => $this->salesPage, 'pageSize' => self::SALES_PAGE_SIZE],
            'payments' => $payments,
            'paymentsTotal' => $paymentsTotal,
            'paymentsList' => ['page' => $this->paymentsPage, 'pageSize' => self::PAYMENTS_PAGE_SIZE],
            'openSales' => CustomerPaymentService::getOpenSales($this->customerId),
            ...CustomerService::getActivityTotals($this->customerId),
            'accounts' => PaymentAccountService::listPaymentAccounts(),
        ]);
    }
}
