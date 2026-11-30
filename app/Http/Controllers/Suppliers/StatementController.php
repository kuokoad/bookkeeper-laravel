<?php

declare(strict_types=1);

namespace App\Http\Controllers\Suppliers;

use App\Domain\Errors\NotFoundError;
use App\Http\Controllers\Controller;
use App\Livewire\Accounts\Show as AccountShow;
use App\Services\SettingsService;
use App\Services\SupplierService;
use App\Support\Clock;
use App\Support\Filters\Filters;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * One supplier's statement with a running balance, over ?from= to ?to=
 * (inclusive; this year when neither is given). A date that is not a real day
 * is ignored, ends given the wrong way round are swapped, and the end never
 * runs past today; the pickers show the dates actually used.
 */
final class StatementController extends Controller
{
    public function __invoke(Request $request, int $id): View
    {
        try {
            $supplier = SupplierService::getSupplier($id);
        } catch (NotFoundError) {
            abort(404);
        }
        $today = Clock::today();
        $from = $request->query('from');
        $to = $request->query('to');
        $given = (is_string($from) && $from !== '') || (is_string($to) && $to !== '');
        $range = Filters::resolveDateRange($given ? 'custom' : 'year', is_string($from) ? $from : null, is_string($to) ? $to : null, $today)['range'];
        $range['to'] = min($range['to'], $today);
        $range['from'] = min($range['from'], $range['to']);

        return view('suppliers.statement', [
            'supplier' => $supplier,
            'settings' => SettingsService::get(),
            'today' => $today,
            'from' => $range['from'],
            'to' => $range['to'],
            'hrefFor' => AccountShow::sourceHref(...),
            ...SupplierService::getSupplierStatement($id, $range['from'], $range['to']),
        ]);
    }
}
