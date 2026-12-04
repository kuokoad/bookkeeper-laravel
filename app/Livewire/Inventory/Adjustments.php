<?php

declare(strict_types=1);

namespace App\Livewire\Inventory;

use App\Services\StockAdjustmentService;
use App\Support\Filters\Filters;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The old inventory/adjustments/page.tsx: every adjustment, newest first, 100 to a page. Reads only. */
#[Title('Stock adjustments')]
final class Adjustments extends Component
{
    private const PAGE_SIZE = 100;

    public array $params = [];

    public function mount(Request $request): void
    {
        $this->params = $request->query();
    }

    public function render(): View
    {
        $total = StockAdjustmentService::countStockAdjustments();
        $page = Filters::clampPage(Filters::parsePage(is_string($this->params['page'] ?? null) ? $this->params['page'] : null, self::PAGE_SIZE)['page'], $total, self::PAGE_SIZE);

        return view('livewire.inventory.adjustments', [
            'adjustments' => StockAdjustmentService::listStockAdjustments(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            'list' => ['page' => $page, 'pageSize' => self::PAGE_SIZE, 'carried' => $page > 1 ? ['page' => (string) $page] : []],
            'total' => $total,
        ]);
    }
}
