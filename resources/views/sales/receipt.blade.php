@php
    use App\View\Format;
    $lineQty = fn (array $item) => $item['entryUnit'] && $item['entryQtyMilli'] !== null
        ? Format::qty((int) $item['entryQtyMilli'], $item['entryUnit'])
        : Format::qty((int) $item['qtyMilli'], $item['unit']);
    $currency = $settings->currency_code ?? 'GHS';
@endphp
<x-layouts::app title="Receipt">
    {{--
        Laid out for an 80mm till roll: 72mm of print width (what 80mm thermal
        heads mark) and 4mm either side. On screen the paper is drawn the same
        width, so the preview is the printout. The page is as long as the
        receipt (set just before printing), so the roll is cut under the last
        line instead of feeding a blank sheet or breaking across two.
        Thermal heads print no grey: everything is black on paper.
        Scoped by being on this route.
    --}}
    <style>
        @page { size: 80mm 297mm; margin: 0; }
        .receipt-paper { width: 72mm; box-sizing: content-box; }
        @media print {
            body { padding: 4mm !important; }
            .receipt-paper { width: 72mm !important; }
            .receipt-paper *, .receipt-paper { color: #000 !important; border-color: #000 !important; background: transparent !important; }
            .receipt-paper img { filter: grayscale(1); }
        }
    </style>
    <div class="mx-auto w-fit">
        <div class="no-print mb-4 flex items-center justify-between gap-2">
            <x-button variant="secondary" size="sm" href="/sales/{{ $sale['id'] }}">Back</x-button>
            <x-button size="sm" x-data x-on:click="window.print()">Print</x-button>
        </div>

        <article class="receipt-paper rounded-xl border border-line bg-surface-raised p-6 text-sm print:mx-0">
            <header class="mb-4 text-center">
                @if ($settings->has_logo)
                    <img src="/logo?v={{ $settings->logo_updated_at ? strtotime((string) $settings->logo_updated_at) : 0 }}" alt="" class="mx-auto mb-2 max-h-16 max-w-40 object-contain">
                @endif
                <h1 class="text-lg font-semibold text-content">{{ $settings->business_name ?? 'NunaBooks' }}</h1>
                @if ($settings->tagline)<p class="text-xs text-content-muted">{{ $settings->tagline }}</p>@endif
                @if ($settings->address)<p class="text-xs text-content-muted">{{ $settings->address }}</p>@endif
                @if ($settings->phone)<p class="text-xs text-content-muted">{{ $settings->phone }}</p>@endif
            </header>

            <div class="mb-4 border-y border-dashed border-line py-2 text-xs">
                <div class="flex justify-between"><span class="text-content-muted">Receipt</span><span class="font-medium text-content">{{ $sale['receiptNo'] }}</span></div>
                {{-- The trading date; only the time of day comes from occurredAt. --}}
                <div class="flex justify-between"><span class="text-content-muted">Date</span><span class="text-content">@date($sale['businessDate']) {{ \Illuminate\Support\Str::after(Format::dateTime($sale['occurredAt']), ', ') }}</span></div>
                @if ($sale['customerName'])
                    <div class="flex justify-between"><span class="text-content-muted">Customer</span><span class="text-content">{{ $sale['customerName'] }}</span></div>
                @endif
            </div>

            @if ($sale['status'] === 'VOIDED')
                <p class="mb-4 border border-danger/40 bg-danger-soft px-3 py-2 text-center text-xs font-semibold text-content">VOIDED — {{ $sale['voidReason'] }}</p>
            @endif

            {{-- One item per block: the name gets the full width, the figures the line under it. --}}
            <ul class="mb-3">
                @foreach ($sale['items'] as $item)
                    <li class="break-inside-avoid py-1">
                        <div class="text-content">{{ $item['productName'] }}</div>
                        <div class="flex justify-between gap-2">
                            <span class="tabular text-content-muted">{{ $lineQty($item) }} × {{ Format::money((int) $item['unitPriceMinor'], bare: true) }}</span>
                            <span class="tabular font-medium text-content">{{ Format::money((int) $item['lineTotalMinor'], bare: true) }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>

            <dl class="space-y-1 border-t border-dashed border-line pt-2">
                <div class="flex justify-between"><dt class="text-content-muted">Subtotal</dt><dd class="tabular text-content">{{ Format::money($totals['subtotal'], bare: true) }}</dd></div>
                @if ($totals['discount'] > 0)
                    <div class="flex justify-between"><dt class="text-content-muted">Discount</dt><dd class="tabular text-content">−{{ Format::money($totals['discount'], bare: true) }}</dd></div>
                @endif
                @unless ($totals['taxWithinTotal'])
                    @foreach ($sale['taxes'] as $line)
                        @if ((int) $line['amountMinor'] !== 0)
                            <div class="flex justify-between"><dt class="text-content-muted">{{ $line['name'] }}</dt><dd class="tabular text-content">{{ Format::money((int) $line['amountMinor'], bare: true) }}</dd></div>
                        @endif
                    @endforeach
                @endunless
                <div class="flex justify-between border-t border-line pt-1 text-base font-semibold"><dt class="text-content">Total</dt><dd class="tabular text-content">{{ Format::money($totals['total'], currencyCode: $currency) }}</dd></div>
                @if ($totals['taxWithinTotal'])
                    @foreach ($sale['taxes'] as $line)
                        @if ((int) $line['amountMinor'] !== 0)
                            <div class="flex justify-between text-xs"><dt class="text-content-muted">includes {{ $line['name'] }}</dt><dd class="tabular text-content-muted">{{ Format::money((int) $line['amountMinor'], bare: true) }}</dd></div>
                        @endif
                    @endforeach
                @endif
            </dl>

            <dl class="mt-3 space-y-1 border-t border-dashed border-line pt-2 text-xs">
                @foreach ($paid as $line)
                    <div class="flex justify-between"><dt class="text-content-muted">{{ $line['label'] }}</dt><dd class="tabular text-content">{{ Format::money($line['amount'], bare: true) }}</dd></div>
                @endforeach
                @if ($change > 0)
                    <div class="flex justify-between font-semibold"><dt class="text-content">Change</dt><dd class="tabular text-content">{{ Format::money($change, bare: true) }}</dd></div>
                @endif
                @if ($sale['outstandingMinor'] > 0)
                    <div class="flex justify-between font-semibold"><dt class="text-content">Balance owing</dt><dd class="tabular text-content">{{ Format::money((int) $sale['outstandingMinor'], bare: true) }}</dd></div>
                @endif
            </dl>

            <footer class="mt-5 border-t border-dashed border-line pt-3 text-center text-xs text-content-muted">
                <p>Thank you.</p>
                @if ($sale['note'])<p class="mt-1 italic">{{ $sale['note'] }}</p>@endif
            </footer>
        </article>
    </div>
    <script>
        // Size the page to the receipt so the roll stops under the last line.
        // Measured on screen, where the paper is already 72mm wide; the padding
        // the screen card adds is taken off, and 8mm of body padding put back.
        window.addEventListener('beforeprint', () => {
            const paper = document.querySelector('.receipt-paper');
            const css = getComputedStyle(paper);
            const px = paper.offsetHeight - parseFloat(css.paddingTop) - parseFloat(css.paddingBottom) - parseFloat(css.borderTopWidth) - parseFloat(css.borderBottomWidth);
            const mm = Math.ceil(px * 25.4 / 96) + 14;
            let sheet = document.getElementById('receipt-page');
            if (!sheet) { sheet = document.createElement('style'); sheet.id = 'receipt-page'; document.body.appendChild(sheet); }
            sheet.textContent = '@page { size: 80mm ' + mm + 'mm; margin: 0; }';
        });
    </script>
    @if ($autoPrint)
        {{-- Once per visit: the flag leaves the address first, so a refresh or Back does not print again. --}}
        <script>
            window.addEventListener('load', () => { window.history.replaceState(null, '', window.location.pathname); window.print(); });
        </script>
    @endif
</x-layouts::app>
