<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Tx;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\Journal;
use App\Domain\BusinessDate;
use App\Domain\Errors\ConflictError;
use App\Domain\Errors\NotFoundError;
use App\Domain\Errors\PeriodLockedError;
use App\Domain\Errors\ValidationError;
use App\Domain\JsCompat;
use App\Domain\Money;
use App\Enums\AuditAction;
use App\Enums\JournalSourceType;
use App\Support\Clock;
use App\Support\Filters\Filters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Suppliers and what the shop owes them. A port of the old supplier.service.ts,
 * the mirror of CustomerService: no balance is stored, it is the Accounts
 * Payable journal lines tagged with the supplier (credits less debits).
 *
 * Input: ['name', 'contactPerson'?, 'phone'?, 'email'?, 'address'?, 'notes'?].
 */
final class SupplierService
{
    /**
     * The supplier page's "Total bought" (posted purchases net of supplier returns, as the purchase
     * report's Net and the customer page; the old page left returns in) and
     * "Total paid later" (posted payments) over all time (D24, as for customers): the old page
     * summed only the 100 of each it listed.
     *
     * @return array{totalBought: int, totalPaid: int}
     */
    public static function getActivityTotals(int $supplierId): array
    {
        return [
            // A return's total is negative, so this is net of returns, as the purchase report's Net (D24).
            'totalBought' => (int) DB::table('purchases')->where('purchases.supplier_id', $supplierId)->where('purchases.status', 'POSTED')->whereIn('purchases.kind', ['PURCHASE', 'RETURN'])->sum('purchases.total_minor'),
            'totalPaid' => (int) DB::table('supplier_payments')->where('supplier_payments.supplier_id', $supplierId)->where('supplier_payments.status', 'POSTED')->sum('supplier_payments.amount_minor'),
        ];
    }

    public const SUPPLIER_SORTS = ['name', 'balance'];

    /** A supplier's payable balance as SQL, correlated on the outer suppliers row. */
    private const BALANCE_SQL = '(SELECT COALESCE(SUM(`jl`.`credit_minor` - `jl`.`debit_minor`), 0)
        FROM `journal_lines` `jl` JOIN `accounts` `a` ON `a`.`id` = `jl`.`account_id`
        WHERE `jl`.`supplier_id` = `suppliers`.`id` AND `a`.`code` = \''.ChartOfAccounts::ACCOUNTS_PAYABLE.'\')';

    /** What the shop owes this supplier: A/P credits less debits tagged to them. */
    public static function getSupplierBalance(int $supplierId): int
    {
        $row = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.supplier_id', $supplierId)
            ->where('accounts.code', ChartOfAccounts::ACCOUNTS_PAYABLE)
            ->selectRaw('COALESCE(SUM(`journal_lines`.`debit_minor`), 0) AS d, COALESCE(SUM(`journal_lines`.`credit_minor`), 0) AS c')
            ->first();

        return Money::subtract((int) $row->c, (int) $row->d);
    }

    /**
     * @param  list<int>|null  $supplierIds  only these suppliers (a page of them); null for everyone
     * @return array<int, int> every supplier's balance, by id
     */
    public static function getAllSupplierBalances(?array $supplierIds = null): array
    {
        return DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.code', ChartOfAccounts::ACCOUNTS_PAYABLE)
            ->whereNotNull('journal_lines.supplier_id')
            ->when($supplierIds !== null, fn (Builder $q) => $q->whereIn('journal_lines.supplier_id', $supplierIds))
            ->groupBy('journal_lines.supplier_id')
            ->selectRaw('`journal_lines`.`supplier_id` AS id, COALESCE(SUM(`journal_lines`.`credit_minor`), 0) - COALESCE(SUM(`journal_lines`.`debit_minor`), 0) AS b')
            ->pluck('b', 'id')
            ->map(fn ($b): int => (int) $b)
            ->all();
    }

    /** This supplier's Accounts Payable lines joined to their entries, unordered. */
    private static function payableLines(int $supplierId): Builder
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.supplier_id', $supplierId)
            ->where('accounts.code', ChartOfAccounts::ACCOUNTS_PAYABLE);
    }

    /**
     * One supplier's statement over a period, inclusive at both ends: what was
     * owed before it (every earlier line, not worked back from today), each
     * movement oldest first with the balance after it, and the closing figure.
     * Read from the same A/P lines as getSupplierBalance, so the closing figure
     * is the balance on the last day. A purchase paid in full at delivery never
     * touched what was owed, so it is not a line. A void is its own line on the
     * day it was voided, described by its memo (its lines copy the original's).
     *
     * @return array{opening: int, increase: int, decrease: int, closing: int, truncated: bool,
     *     lines: list<array{entryId: int, entryNo: string, date: string, sourceType: string, sourceId: ?int, detail: string, increase: int, decrease: int, balance: int}>}
     */
    public static function getSupplierStatement(int $supplierId, string $from, string $to): array
    {
        $opening = (int) self::payableLines($supplierId)->where('journal_entries.entry_date', '<', $from)
            ->selectRaw('COALESCE(SUM(`journal_lines`.`credit_minor` - `journal_lines`.`debit_minor`), 0) AS net')->value('net');

        $window = fn (): Builder => self::payableLines($supplierId)->whereBetween('journal_entries.entry_date', [$from, $to]);
        $totals = $window()->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(`journal_lines`.`credit_minor`), 0) AS up, COALESCE(SUM(`journal_lines`.`debit_minor`), 0) AS down')->first();

        $rows = $window()
            ->selectRaw('`journal_entries`.`id` AS entry_id, `journal_entries`.`entry_no`, `journal_entries`.`entry_date`,
                `journal_entries`.`source_type`, `journal_entries`.`source_id`, `journal_entries`.`memo`,
                `journal_entries`.`reverses_entry_id`, `journal_lines`.`description`,
                `journal_lines`.`credit_minor` AS up, `journal_lines`.`debit_minor` AS down,
                ? + SUM(`journal_lines`.`credit_minor` - `journal_lines`.`debit_minor`)
                    OVER (ORDER BY `journal_entries`.`entry_date` ASC, `journal_entries`.`id` ASC, `journal_lines`.`id` ASC
                          ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS balance', [$opening])
            ->orderBy('journal_entries.entry_date')->orderBy('journal_entries.id')->orderBy('journal_lines.id')
            ->limit(Filters::MAX_LIST_ROWS)
            ->get();

        $increase = (int) $totals->up;
        $decrease = (int) $totals->down;

        return [
            'opening' => $opening,
            'increase' => $increase,
            'decrease' => $decrease,
            'closing' => Money::subtract(Money::add($opening, $increase), $decrease),
            'truncated' => (int) $totals->cnt > $rows->count(),
            'lines' => $rows->map(fn (object $row): array => [
                'entryId' => (int) $row->entry_id,
                'entryNo' => $row->entry_no,
                'date' => (string) $row->entry_date,
                'sourceType' => $row->source_type,
                'sourceId' => $row->source_id === null ? null : (int) $row->source_id,
                'detail' => (string) ($row->reverses_entry_id !== null ? $row->memo : ($row->description ?? $row->memo)),
                'increase' => (int) $row->up,
                'decrease' => (int) $row->down,
                'balance' => (int) $row->balance,
            ])->all(),
        ];
    }

    /** Owed by the shop to everyone: the payables figure. */
    public static function getTotalPayables(): int
    {
        return Money::sum(self::getAllSupplierBalances());
    }

    /**
     * Lock order (Tx): the supplier row, after any products and before any
     * document, so an overpayment check, refund cap or allocation is read from
     * a balance no other writer can move until this one commits.
     */
    public static function lockSupplier(int $supplierId): ?object
    {
        return DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
    }

    public static function recordOpeningDebt(int $supplierId, int $amount, string $date, Actor $actor): void
    {
        BusinessDate::assertNotFuture($date, Clock::today(), 'opening debt');
        if ($amount <= 0) {
            throw new ValidationError('Enter an opening debt greater than zero.');
        }
        Tx::run(function () use ($supplierId, $amount, $date, $actor): void {
            $supplier = self::lockSupplier($supplierId) ?? throw new NotFoundError('Supplier', $supplierId);
            // The journal is the record: a second entry would double the debt.
            if (self::openingEntriesQuery()->where('journal_entries.source_id', $supplierId)->exists()) {
                throw new ConflictError('Opening debt has already been entered for this supplier.');
            }
            if (! $supplier->is_active) {
                throw new ConflictError("{$supplier->name} is archived. Restore them before entering opening debt.");
            }
            // Dated before every purchase and payment, so allocation (opening first) and ageing agree.
            $first = collect([
                DB::table('purchases')->where('purchases.supplier_id', $supplierId)->where('purchases.status', 'POSTED')->min('purchases.business_date'),
                DB::table('supplier_payments')->where('supplier_payments.supplier_id', $supplierId)->where('supplier_payments.status', 'POSTED')->min('supplier_payments.business_date'),
            ])->filter()->min();
            if ($first !== null) {
                $firstDay = PeriodLockedError::forUser((string) $first);
                $lockedBefore = JournalService::readLockDate();
                // Every date before the first activity is locked: say so, rather than send the owner between two refusals.
                if ($lockedBefore !== null && $lockedBefore >= BusinessDate::addDays((string) $first, -1)) {
                    throw new ConflictError('The books are closed up to '.PeriodLockedError::forUser($lockedBefore).", and opening debt must be dated before {$supplier->name}'s first purchase or payment on {$firstDay}, so no date is open. Ask the owner to move the lock back before {$firstDay}.");
                }
                if ($date >= $first) {
                    throw new ConflictError("Opening debt must be dated before {$supplier->name}'s first purchase or payment, on {$firstDay}.");
                }
            }
            // A balance already in the system means the same debt may be entered twice.
            $balance = self::getSupplierBalance($supplierId);
            if ($balance !== 0) {
                $currency = DB::table('business_settings')->where('id', 1)->value('currency_code') ?? 'GHS';
                throw new ConflictError($balance > 0
                    ? "You owe {$supplier->name} ".Money::format($balance, $currency).' for what is recorded here. Pay that first, then enter the opening debt.'
                    : "{$supplier->name} holds a credit of ".Money::format(-$balance, $currency).' here. Void that payment, enter the opening debt, then record the payment again.');
            }
            $posted = JournalService::post($date, JournalSourceType::OpeningBalance, [
                Journal::debit(JournalService::accountIdByCode(ChartOfAccounts::OPENING_BALANCE_EQUITY), $amount),
                Journal::credit(JournalService::accountIdByCode(ChartOfAccounts::ACCOUNTS_PAYABLE), $amount, ['supplierId' => $supplierId]),
            ], sourceId: $supplierId, memo: "Opening debt for {$supplier->name}", isOpening: true, actor: $actor);
            AuditService::write(AuditAction::Create, 'supplier_opening_debt', "Recorded opening debt for {$supplier->name}", $supplierId, $actor, [
                'amountMinor' => $amount, 'businessDate' => $date, 'entryNo' => $posted['entryNo'],
            ]);
        });
    }

    /**
     * The opening-debt journal entries: one per supplier, tagged by source_id (setup balances carry none).
     * Joined to the supplier's A/P credit line, so a reversed or edited link cannot hide a debt.
     */
    private static function openingEntriesQuery(): Builder
    {
        return DB::table('journal_entries')
            ->join('journal_lines', 'journal_lines.entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.source_type', JournalSourceType::OpeningBalance->value)
            ->whereNotNull('journal_entries.source_id')
            ->where('accounts.code', ChartOfAccounts::ACCOUNTS_PAYABLE)
            ->where('journal_lines.credit_minor', '>', 0)
            ->whereColumn('journal_lines.supplier_id', 'journal_entries.source_id');
    }

    /** Opening documents with the portion still unpaid, optionally as of a trading date. */
    public static function openingDebts(?int $supplierId = null, ?string $asAt = null): Collection
    {
        $payments = DB::table('supplier_payments')->where('supplier_payments.opening_paid_minor', '>', 0)
            ->when($supplierId !== null, fn ($q) => $q->where('supplier_payments.supplier_id', $supplierId));
        SupplierPaymentService::filterEffectivePayments($payments, $asAt);
        $payments->groupBy('supplier_payments.supplier_id')
            ->selectRaw('supplier_payments.supplier_id, SUM(supplier_payments.opening_paid_minor) AS paid');

        return self::openingEntriesQuery()
            ->join('suppliers', 'suppliers.id', '=', 'journal_entries.source_id')
            ->leftJoinSub($payments, 'payments', 'payments.supplier_id', '=', 'suppliers.id')
            ->when($supplierId !== null, fn ($q) => $q->where('suppliers.id', $supplierId))
            ->when($asAt !== null, fn ($q) => $q->where('journal_entries.entry_date', '<=', $asAt))
            ->get(['suppliers.id AS supplier_id', 'suppliers.name', 'suppliers.phone', 'journal_entries.entry_date AS business_date',
                'journal_lines.credit_minor AS amount', DB::raw('journal_lines.credit_minor - COALESCE(payments.paid, 0) AS outstanding')]);
    }

    public static function createSupplier(array $input, Actor $actor): int
    {
        $name = JsCompat::trim($input['name'] ?? '');
        if ($name === '') {
            throw new ValidationError('Enter the supplier’s name.');
        }

        return Tx::run(function () use ($input, $name, $actor): int {
            $now = Clock::now();
            $at = Clock::stamp($now);
            $id = (int) DB::table('suppliers')->insertGetId([
                'name' => $name,
                ...self::contact($input),
                'is_active' => true,
                'created_by' => $actor->id,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            AuditService::write(AuditAction::Create, 'supplier', "Added supplier \"{$name}\"", $id, $actor, null, $now);

            return $id;
        });
    }

    public static function updateSupplier(int $id, array $input, Actor $actor): void
    {
        $name = JsCompat::trim($input['name'] ?? '');
        if ($name === '') {
            throw new ValidationError('Enter the supplier’s name.');
        }

        Tx::run(function () use ($id, $input, $name, $actor): void {
            $existing = self::lockSupplier($id) ?? throw new NotFoundError('Supplier', $id);
            $now = Clock::now();
            DB::table('suppliers')->where('id', $id)->update(['name' => $name, ...self::contact($input), 'updated_at' => Clock::stamp($now)]);
            AuditService::write(AuditAction::Update, 'supplier', "Updated supplier \"{$name}\"", $id, $actor, [
                'before' => ['name' => $existing->name],
                'after' => ['name' => $name],
            ], $now);
        });
    }

    /** Archiving is refused while money is still owed: an archived creditor is a forgotten debt. */
    public static function setSupplierActive(int $id, bool $isActive, Actor $actor): void
    {
        Tx::run(function () use ($id, $isActive, $actor): void {
            $existing = self::lockSupplier($id) ?? throw new NotFoundError('Supplier', $id);
            if (! $isActive && self::getSupplierBalance($id) !== 0) {
                throw new ConflictError("You still owe {$existing->name}. Settle the balance before archiving them.");
            }

            $now = Clock::now();
            DB::table('suppliers')->where('id', $id)->update(['is_active' => $isActive, 'updated_at' => Clock::stamp($now)]);
            AuditService::write(
                $isActive ? AuditAction::Restore : AuditAction::Archive,
                'supplier',
                ($isActive ? 'Restored' : 'Archived')." supplier \"{$existing->name}\"",
                $id,
                $actor,
                null,
                $now,
            );
        });
    }

    // --- reads --------------------------------------------------------------

    /**
     * Query keys: search, includeInactive, supplierStatus ('active'|'archived'),
     * balanceState ('owing'|'zero'|'credit'), owingOnly, sort, direction, limit, offset.
     *
     * @return list<array>
     */
    public static function listSuppliers(array $query = []): array
    {
        $q = DB::table('suppliers');
        self::applyConditions($q, $query);

        $ascending = ($query['direction'] ?? 'asc') === 'asc';
        if (($query['sort'] ?? null) === 'balance') {
            $q->orderByRaw(self::BALANCE_SQL.($ascending ? ' ASC' : ' DESC'))->orderByRaw('LOWER(`suppliers`.`name`) ASC');
        } else {
            $q->orderByRaw('LOWER(`suppliers`.`name`) '.($ascending ? 'ASC' : 'DESC'));
        }

        $rows = $q->limit(min($query['limit'] ?? 200, Filters::MAX_LIST_ROWS))->offset($query['offset'] ?? 0)->get(['suppliers.*']);
        $balances = self::getAllSupplierBalances($rows->map(fn (object $row): int => (int) $row->id)->all());

        return $rows->map(fn (object $row): array => self::item($row, $balances[(int) $row->id] ?? 0))->all();
    }

    /** How many suppliers match, ignoring the page. */
    public static function countSuppliers(array $query = []): int
    {
        $q = DB::table('suppliers');
        self::applyConditions($q, $query);

        return $q->count();
    }

    /** Just enough to fill a filter dropdown, uncapped; owingOnly keeps those the shop owes. @return list<array{id: int, name: string, isActive: bool}> */
    public static function listSupplierOptions(bool $includeInactive = false, bool $owingOnly = false): array
    {
        $q = DB::table('suppliers');
        if (! $includeInactive) {
            $q->where('suppliers.is_active', true);
        }
        if ($owingOnly) {
            $q->whereRaw(self::BALANCE_SQL.' > 0');
        }

        return $q->orderByRaw('LOWER(`suppliers`.`name`) ASC')->get(['id', 'name', 'is_active'])
            ->map(fn (object $r): array => ['id' => (int) $r->id, 'name' => $r->name, 'isActive' => (bool) $r->is_active])->all();
    }

    public static function getSupplier(int $id): array
    {
        $row = DB::table('suppliers')->where('id', $id)->first() ?? throw new NotFoundError('Supplier', $id);

        return self::item($row, self::getSupplierBalance($id));
    }

    private static function item(object $row, int $balance): array
    {
        return [
            'id' => (int) $row->id,
            'name' => $row->name,
            'contactPerson' => $row->contact_person,
            'phone' => $row->phone,
            'email' => $row->email,
            'address' => $row->address,
            'notes' => $row->notes,
            'balance' => $balance,
            'isActive' => (bool) $row->is_active,
        ];
    }

    private static function applyConditions(Builder $q, array $query): void
    {
        $status = $query['supplierStatus'] ?? null;
        if ($status === 'active') {
            $q->where('suppliers.is_active', true);
        } elseif ($status === 'archived') {
            $q->where('suppliers.is_active', false);
        } elseif (! ($query['includeInactive'] ?? false)) {
            $q->where('suppliers.is_active', true);
        }

        $state = $query['balanceState'] ?? (($query['owingOnly'] ?? false) ? 'owing' : null);
        match ($state) {
            'owing' => $q->whereRaw(self::BALANCE_SQL.' > 0'),
            'zero' => $q->whereRaw(self::BALANCE_SQL.' = 0'),
            'credit' => $q->whereRaw(self::BALANCE_SQL.' < 0'),
            default => null,
        };

        $search = JsCompat::trim($query['search'] ?? '');
        if ($search !== '') {
            $term = CatalogService::containsPattern(mb_strtolower($search));
            $q->where(fn (Builder $w) => $w
                ->whereRaw('LOWER(`suppliers`.`name`) LIKE ?', [$term])
                ->orWhereRaw("LOWER(COALESCE(`suppliers`.`phone`, '')) LIKE ?", [$term])
                ->orWhereRaw("LOWER(COALESCE(`suppliers`.`contact_person`, '')) LIKE ?", [$term])
                ->orWhereRaw("LOWER(COALESCE(`suppliers`.`email`, '')) LIKE ?", [$term]));
        }
    }

    /** Optional contact fields: trimmed, and empty becomes null, as `?.trim() || null` did. */
    private static function contact(array $input): array
    {
        $clean = fn (?string $v): ?string => ($v === null || JsCompat::trim($v) === '') ? null : JsCompat::trim($v);

        return [
            'contact_person' => $clean($input['contactPerson'] ?? null),
            'phone' => $clean($input['phone'] ?? null),
            'email' => $clean($input['email'] ?? null),
            'address' => $clean($input['address'] ?? null),
            'notes' => $clean($input['notes'] ?? null),
        ];
    }
}
