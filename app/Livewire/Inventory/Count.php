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
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A full stock count (issue #1): what the books held when the screen opened is
 * kept, staff type what is on the shelf, and only the differences are posted,
 * as one Stock count correction. Sales during the count do not distort it,
 * because the difference is taken against the figure saved at the start.
 * One sitting: nothing is stored between visits.
 */
#[Title('Stock count')]
final class Count extends Component
{
    /** Book quantity of each listed product when the count started: productId => milli-units. */
    #[Locked]
    public array $expected = [];

    /** UTC stamp of when the count started. */
    #[Locked]
    public string $startedAt = '';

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
        foreach (self::products() as $product) {
            $this->expected[$product['id']] = $product['qtyOnHand'];
            $this->rows[$product['id']] = ['cartons' => '', 'loose' => '', 'value' => ''];
        }
    }

    /**
     * What a row says was counted, in milli-units of the base unit: null when it was not counted.
     *
     * @throws ValidationError when what was typed cannot be read
     */
    private static function counted(array $product, array $row): ?int
    {
        $cartons = trim((string) ($row['cartons'] ?? ''));
        $loose = trim((string) ($row['loose'] ?? ''));
        if ($cartons === '' && $loose === '') {
            return null;
        }
        $name = $product['name'];
        $total = 0;
        if ($cartons !== '') {
            if ($product['altFactor'] === null) {
                throw new ValidationError("\"{$name}\" has no carton size. Count it in {$product['unit']}.");
            }
            $entry = Quantity::parse($cartons);
            if ($entry < 0) {
                throw new ValidationError("\"{$name}\": a count cannot be negative.");
            }
            $total = Quantity::toBase($entry, $product['altFactor']);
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
            foreach (self::products() as $product) {
                $id = $product['id'];
                if (! array_key_exists($id, $this->expected)) {
                    continue; // added since the count started; it was not on this count
                }
                $counted = self::counted($product, $this->rows[$id] ?? []);
                if ($counted === null) {
                    continue;
                }
                $countedProducts++;
                $difference = Quantity::subtract($counted, (int) $this->expected[$id]);
                if ($difference === 0) {
                    continue;
                }
                if ($difference < 0) {
                    $items[] = ['productId' => $id, 'direction' => 'OUT', 'qty' => Quantity::negate($difference)];

                    continue;
                }
                if ((int) $this->expected[$id] > 0) {
                    $items[] = ['productId' => $id, 'direction' => 'IN', 'qty' => $difference, 'atAverageCost' => true];

                    continue;
                }
                $typed = trim((string) ($this->rows[$id]['value'] ?? ''));
                if ($typed === '') {
                    throw new ValidationError("\"{$product['name']}\" has no stock in the books, so it has no average cost. Enter the value of the extra stock.");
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
            if (! array_key_exists($id, $this->expected)) {
                continue;
            }
            try {
                $counted = self::counted($product, $this->rows[$id] ?? []);
            } catch (DomainError) {
                $counted = null;
            }
            $books = (int) $this->expected[$id];
            $difference = $counted === null ? null : Quantity::subtract($counted, $books);
            $rows[] = [
                'product' => $product,
                'books' => $books,
                'difference' => $difference,
                'needsValue' => $difference !== null && $difference > 0 && $books <= 0,
            ];
        }

        return view('livewire.inventory.count', ['lines' => $rows]);
    }
}
