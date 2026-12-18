<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Services\SupplierPaymentService;
use Illuminate\Support\Facades\DB;

/**
 * Money a customer paid the shop that is not set against any invoice: an
 * advance. Read from the payments and their allocations, never as balance
 * less rows, so a statement can show it as its own line and still flag a
 * real mismatch with the ledger. As at a day, the same rule as the
 * outstanding figures (D32): payments dated by then, counting one voided later,
 * and only allocations to invoices dated by then (a backdated payment set
 * against a later invoice was still an advance that day). Each payment's
 * advance is floored at zero, so an over-allocated payment cannot hide
 * another's advance.
 *
 * Suppliers the same way, with the part of a payment that went to the
 * supplier's opening debt taken off too (it settled that debt, not a document).
 */
final class UnallocatedPayments
{
    public static function forCustomer(int $customerId, ?string $asAt = null): int
    {
        return self::byCustomer($asAt, $customerId)[$customerId] ?? 0;
    }

    /**
     * Every customer's advance as at a day (today when null), customers with none left out.
     *
     * @return array<int, int> customer id => advance
     */
    public static function byCustomer(?string $asAt = null, ?int $customerId = null): array
    {
        [$allocated, $allocatedBindings] = $asAt === null
            ? ['SELECT COALESCE(SUM(`a`.`amount_minor`), 0) FROM `customer_payment_allocations` `a` WHERE `a`.`payment_id` = `p`.`id`', []]
            : ['SELECT COALESCE(SUM(`a`.`amount_minor`), 0) FROM `customer_payment_allocations` `a`
                JOIN `sales` `s` ON `s`.`id` = `a`.`sale_id` WHERE `a`.`payment_id` = `p`.`id` AND `s`.`business_date` <= ?', [$asAt]];
        [$standing, $standingBindings] = $asAt === null
            ? ["`p`.`status` = 'POSTED'", []]
            : ["`p`.`business_date` <= ? AND (`p`.`status` = 'POSTED' OR COALESCE((SELECT `v`.`entry_date` FROM `journal_entries` `v`
                WHERE `v`.`reverses_entry_id` = `p`.`journal_entry_id` ORDER BY `v`.`id` LIMIT 1), DATE(`p`.`voided_at`)) > ?)", [$asAt, $asAt]];
        [$ofCustomer, $customerBindings] = $customerId === null ? ['', []] : ['`p`.`customer_id` = ? AND ', [$customerId]];

        $rows = DB::select(
            'SELECT `p`.`customer_id` AS id, SUM(GREATEST(0, `p`.`amount_minor` - ('.$allocated.'))) AS u
            FROM `customer_payments` `p` WHERE '.$ofCustomer.$standing.' GROUP BY `p`.`customer_id`',
            [...$allocatedBindings, ...$customerBindings, ...$standingBindings],
        );

        return array_filter(array_column(array_map(fn (object $r): array => ['id' => (int) $r->id, 'u' => (int) $r->u], $rows), 'u', 'id'), fn (int $u): bool => $u !== 0);
    }

    /**
     * Every supplier's advance as at a day (today when null), suppliers with none left out.
     * The same rule the books check counts as supplier credit.
     *
     * @return array<int, int> supplier id => advance
     */
    public static function bySupplier(?string $asAt = null): array
    {
        [$allocated, $bindings] = $asAt === null
            ? ['SELECT COALESCE(SUM(`a`.`amount_minor`), 0) FROM `supplier_payment_allocations` `a` WHERE `a`.`payment_id` = `supplier_payments`.`id`', []]
            : ['SELECT COALESCE(SUM(`a`.`amount_minor`), 0) FROM `supplier_payment_allocations` `a`
                JOIN `purchases` `d` ON `d`.`id` = `a`.`purchase_id` WHERE `a`.`payment_id` = `supplier_payments`.`id` AND `d`.`business_date` <= ?', [$asAt]];
        $payments = DB::table('supplier_payments')->groupBy('supplier_payments.supplier_id')->selectRaw(
            '`supplier_payments`.`supplier_id` AS id, SUM(GREATEST(0, `supplier_payments`.`amount_minor` - `supplier_payments`.`opening_paid_minor` - ('.$allocated.'))) AS u',
            $bindings,
        );
        SupplierPaymentService::filterEffectivePayments($payments, $asAt);

        return array_filter(array_map('intval', $payments->pluck('u', 'id')->all()), fn (int $u): bool => $u !== 0);
    }
}
