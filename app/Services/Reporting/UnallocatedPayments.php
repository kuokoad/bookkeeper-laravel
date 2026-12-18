<?php

declare(strict_types=1);

namespace App\Services\Reporting;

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
}
