<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Livewire\Inventory\Count;
use App\Services\SettingsService;
use App\Support\Clock;
use Illuminate\View\View;

/**
 * The paper a counter walks the shelves with (issue #1). It shows no book
 * quantities, so what gets written down is what is on the shelf.
 */
final class CountSheetController extends Controller
{
    public function __invoke(): View
    {
        return view('inventory.count-sheet', [
            'products' => Count::products(),
            'settings' => SettingsService::get(),
            'today' => Clock::today(),
        ]);
    }
}
