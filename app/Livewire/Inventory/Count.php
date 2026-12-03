<?php

declare(strict_types=1);

namespace App\Livewire\Inventory;

use App\Auth\Principal;
use App\Domain\Errors\DomainError;
use App\Domain\Errors\ValidationError;
use App\Domain\Money;
use App\Domain\Quantity;
use App\Enums\AdjustmentReason;
use App\Services\CatalogService;
use App\Services\StockAdjustmentService;
use App\Support\Clock;
use App\View\Format;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A full stock count (issue #1): staff type what is on the shelf, and only the
 * differences are posted, as one Stock count correction. Each product's book
 * figure is taken the moment its count is typed, so a sale before that moment
 * is in both the shelf and the books, and a sale after it in neither; either
 * way it is not counted twice. One sitting: nothing is stored between visits.
 */
#[Title('Stock count')]
final class Count extends Component
{
    /** The products on this count, as listed when it opened, so one renamed or added meanwhile cannot drop out or slip in. */
    #[Locked]
    public array $productIds = [];

    /** Book quantity of each counted product when its count was typed: productId => milli-units. */
    #[Locked]
    public array $expected = [];

    /** Carton size of each counted product when its count was typed: productId => milli-units, or null for none. */
    #[Locked]
    public array $factors = [];

    /** UTC stamp of when the count started. */
    #[Locked]
    public string $startedAt = '';

    /** Names this count, so the same count sent twice posts once. */
    #[Locked]
    public string $countRef = '';

    /** @var array<int|string, array{cartons: string, loose: string, value: string}> */
    public array $rows = [];

    public ?string $notice = null;

    /**
     * Products a count covers, in sheet order: by category (uncategorised last), then name.
     *
     * @return list<array>
     */
    public static function products(): array
    {
        $products = CatalogService::stockTrackedProducts();
        usort($products, fn (array $a, array $b): int => [$a['categoryName'] === null, mb_strtolower((string) $a['categoryName']), mb_strtolower($a['name']), $a['id']]
            <=> [$b['categoryName'] === null, mb_strtolower((string) $b['categoryName']), mb_strtolower($b['name']), $b['id']]);

        return $products;
    }

    public function mount(): void
    {
        $this->authorize('inventory.create');
        $this->startedAt = Clock::stamp(Clock::now());
        $this->countRef = bin2hex(random_bytes(8));
        foreach (self::products() as $product) {
            $this->productIds[] = $product['id'];
            $this->rows[$product['id']] = ['cartons' => '', 'loose' => '', 'value' => ''];
        }
    }

    /** A count typed: take that product's books now. Cleared: forget them, so typing it again is a fresh count. */
    public function updatedRows(mixed $value, ?string $key = null): void
    {
        if ($key === null) {
            return; // the whole form put back, not one field typed; save takes the books for anything left over
        }
        [$id, $field] = explode('.', $key) + [1 => ''];
        $id = (int) $id;
        if (! in_array($field, ['cartons', 'loose'], true) || ! in_array($id, $this->productIds, true)) {
            return;
        }
        $row = $this->rows[$id] ?? [];
        if (trim((string) ($row['cartons'] ?? '')) === '' && trim((string) ($row['loose'] ?? '')) === '') {
            unset($this->expected[$id], $this->factors[$id]);

            return;
        }
        if (! array_key_exists($id, $this->expected)) {
            $now = DB::table('products')->where('products.id', $id)->first(['products.qty_on_hand_milli', 'products.alt_factor_milli']);
            $this->expected[$id] = (int) ($now->qty_on_hand_milli ?? 0);
            $this->factors[$id] = $now?->alt_factor_milli === null ? null : (int) $now->alt_factor_milli;
        }
    }

    /** The carton size a row was typed against, so a carton changed meanwhile cannot change what was counted. */
    private function factorFor(array $product): ?int
    {
        return array_key_exists($product['id'], $this->factors) ? $this->factors[$product['id']] : $product['altFactor'];
    }

    /**
     * What a row says was counted, in milli-units of the base unit: null when it was not counted.
     *
     * @throws ValidationError when what was typed cannot be read
     */
    private static function counted(array $product, array $row, ?int $factor): ?int
    {
        $cartons = trim((string) ($row['cartons'] ?? ''));
        $loose = trim((string) ($row['loose'] ?? ''));
        if ($cartons === '' && $loose === '') {
            return null;
        }
        $name = $product['name'];
        $total = 0;
        if ($cartons !== '') {
            if ($factor === null) {
                throw new ValidationError("\"{$name}\" has no carton size. Count it in {$product['unit']}.");
            }
            $entry = Quantity::parse($cartons);
            if ($entry < 0) {
                throw new ValidationError("\"{$name}\": a count cannot be negative.");
            }
            $total = Quantity::toBase($entry, $factor);
        }
        if ($loose !== '') {
            $entry = Quantity::parse($loose);
            if ($entry < 0) {
                throw new ValidationError("\"{$name}\": a count cannot be negative.");
            }
            $total = Quantity::add($total, $entry);
        }

        return $total;
    }

    public function save(): void
    {
        $this->authorize('inventory.create');
        $this->resetErrorBag();
        $this->notice = null;

        $items = [];
        $countedProducts = 0;
        try {
            $listed = collect(self::products())->keyBy('id');
            foreach ($this->productIds as $id) {
                $row = $this->rows[$id] ?? [];
                $product = $listed[$id] ?? null;
                if ($product === null) {
                    // Archived or no longer stock-tracked since the count opened: a typed count for it is not silently dropped.
                    if (trim((string) ($row['cartons'] ?? '')) !== '' || trim((string) ($row['loose'] ?? '')) !== '') {
                        throw new ValidationError('A product on this count was archived or stopped being stock-tracked since it opened. Open the stock count again.');
                    }

                    continue;
                }
                $counted = self::counted($product, $row, $this->factorFor($product));
                if ($counted === null) {
                    continue;
                }
                $countedProducts++;
                // Typed without its books being taken (the whole form put back): the books as they stand now.
                $books = (int) ($this->expected[$id] ?? $product['qtyOnHand']);
                $difference = Quantity::subtract($counted, $books);
                if ($difference === 0) {
                    continue;
                }
                if ($difference < 0) {
                    $items[] = ['productId' => $id, 'direction' => 'OUT', 'qty' => Quantity::negate($difference)];

                    continue;
                }
                // The average is read when posting, so it needs stock in the books both when counted and now.
                if ($books > 0 && $product['qtyOnHand'] > 0) {
                    $items[] = ['productId' => $id, 'direction' => 'IN', 'qty' => $difference, 'atAverageCost' => true];

                    continue;
                }
                $typed = trim((string) ($this->rows[$id]['value'] ?? ''));
                if ($typed === '') {
                    throw new ValidationError($books > 0
                        ? "\"{$product['name']}\" has sold out since it was counted, so it has no average cost. Enter the value of the extra stock."
                        : "\"{$product['name']}\" has no stock in the books, so it has no average cost. Enter the value of the extra stock.");
                }
                $value = Money::parse($typed);
                if ($value < 0) {
                    throw new ValidationError("\"{$product['name']}\": a value cannot be negative.");
                }
                $items[] = ['productId' => $id, 'direction' => 'IN', 'qty' => $difference, 'totalCost' => $value];
            }
        } catch (DomainError $e) {
            $this->addError('form', $e->userMessage);

            return;
        }

        if ($countedProducts === 0) {
            $this->addError('form', 'Type what you counted for at least one product. A blank row means it was not counted.');

            return;
        }
        if ($items === []) {
            $this->notice = 'The count matches the books. Nothing to post.';

            return;
        }

        $actor = Principal::load((int) auth()->id())->actor();
        try {
            $result = StockAdjustmentService::createStockAdjustment([
                'businessDate' => Clock::today(),
                'reason' => AdjustmentReason::CountCorrection,
                'note' => 'Stock count started '.Format::dateTime($this->startedAt).", {$countedProducts} ".Format::plural($countedProducts, 'product').' counted',
                'clientRef' => "count-{$this->countRef}",
                'items' => $items,
            ], $actor);
        } catch (DomainError $e) {
            $this->addError('form', $e->userMessage);

            return;
        }

        session()->flash('status', "{$result['adjustmentNo']} saved: ".count($items).' '.Format::plural(count($items), 'difference').' posted from the stock count.');
        $this->redirect("/inventory/adjustments/{$result['adjustmentId']}");
    }

    public function render(): View
    {
        $rows = [];
        foreach (self::products() as $product) {
            $id = $product['id'];
            if (! in_array($id, $this->productIds, true)) {
                continue; // added since the count opened; it is not on this count
            }
            try {
                $counted = self::counted($product, $this->rows[$id] ?? [], $this->factorFor($product));
            } catch (DomainError) {
                $counted = null;
            }
            // Frozen once counted; until then the books as they stand.
            $books = (int) ($this->expected[$id] ?? $product['qtyOnHand']);
            $difference = $counted === null ? null : Quantity::subtract($counted, $books);
            $rows[] = [
                'product' => $product,
                'books' => $books,
                'difference' => $difference,
                'needsValue' => $difference !== null && $difference > 0 && ($books <= 0 || $product['qtyOnHand'] <= 0),
            ];
        }

        return view('livewire.inventory.count', ['lines' => $rows]);
    }
}
