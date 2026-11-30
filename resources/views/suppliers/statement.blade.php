@php
    use App\View\Format;
    $currency = $settings->currency_code ?? 'GHS';
@endphp
<x-layouts::app title="Supplier statement">
    <div class="mx-auto max-w-4xl">
        <div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
            <x-button variant="secondary" size="sm" href="/suppliers/{{ $supplier['id'] }}">Back to {{ $supplier['name'] }}</x-button>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                <label for="from" class="text-xs text-content-muted">From</label>
                <x-date-input id="from" name="from" :value="$from" :max="$today" />
                <label for="to" class="text-xs text-content-muted">To</label>
                <x-date-input id="to" name="to" :value="$to" :max="$today" />
                <x-button variant="secondary" size="sm" type="submit">Show</x-button>
                <x-button size="sm" x-data x-on:click="window.print()">Print</x-button>
            </form>
        </div>

        @if ($truncated)
            <x-alert tone="warning" title="Too many lines to show" class="no-print mb-4">
                This period has more lines than one page can hold. Choose a shorter period. The closing balance below is still correct.
            </x-alert>
        @endif

        <article class="rounded-xl border border-line bg-surface-raised p-6 text-sm">
            <header class="mb-6 flex items-start justify-between gap-4">
                <div class="min-w-0">
                    @if ($settings->has_logo)
                        <img src="/logo?v={{ $settings->logo_updated_at ? strtotime((string) $settings->logo_updated_at) : 0 }}" alt="" class="mb-2 max-h-14 max-w-36 object-contain">
                    @endif
                    <h1 class="text-lg font-semibold text-content">{{ $settings->business_name ?? 'NunaBooks' }}</h1>
                    @if ($settings->tagline)<p class="text-xs text-content-muted">{{ $settings->tagline }}</p>@endif
                    @if ($settings->phone)<p class="text-xs text-content-muted">{{ $settings->phone }}</p>@endif
                </div>
                <div class="shrink-0 text-right">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-content-subtle">Supplier statement</p>
                    <p class="text-xs text-content-muted">@date($from) to @date($to)</p>
                </div>
            </header>

            <section class="mb-6 border-y border-line py-3">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-content-subtle">Supplier</p>
                <p class="font-medium text-content">{{ $supplier['name'] }}</p>
                @if ($supplier['contactPerson'])<p class="text-xs text-content-muted">{{ $supplier['contactPerson'] }}</p>@endif
                @if ($supplier['phone'])<p class="text-xs text-content-muted">{{ $supplier['phone'] }}</p>@endif
            </section>

            <div class="overflow-x-auto">
                <table class="mb-4 w-full text-sm">
                    <thead>
                        <tr class="border-b border-line text-xs uppercase tracking-wide text-content-subtle">
                            <th class="py-1.5 pr-2 text-left font-medium">Date</th>
                            <th class="py-1.5 pr-2 text-left font-medium">Details</th>
                            <th class="py-1.5 pr-2 text-right font-medium">Billed</th>
                            <th class="py-1.5 pr-2 text-right font-medium">Paid or credited</th>
                            <th class="py-1.5 text-right font-medium">You owe</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-line">
                            <td class="py-1.5 pr-2 text-content-muted">@date($from)</td>
                            <td class="py-1.5 pr-2 font-medium text-content" colspan="3">Owed at the start</td>
                            <td class="tabular py-1.5 text-right font-medium text-content">{{ Format::money($opening, true, $currency) }}</td>
                        </tr>
                        @forelse ($lines as $line)
                            @php $href = $hrefFor($line['sourceType'], $line['sourceId']); @endphp
                            <tr class="border-b border-line">
                                <td class="whitespace-nowrap py-1.5 pr-2 text-content-muted">@date($line['date'])</td>
                                <td class="py-1.5 pr-2 text-content">
                                    @if ($href)
                                        <a href="{{ $href }}" class="text-accent hover:underline">{{ $line['detail'] }}</a>
                                    @else
                                        {{ $line['detail'] }}
                                    @endif
                                </td>
                                <td class="tabular py-1.5 pr-2 text-right text-content">{{ $line['increase'] > 0 ? Format::money($line['increase'], true, $currency) : '' }}</td>
                                <td class="tabular py-1.5 pr-2 text-right text-content">{{ $line['decrease'] > 0 ? Format::money($line['decrease'], true, $currency) : '' }}</td>
                                <td class="tabular py-1.5 text-right text-content">{{ Format::money($line['balance'], true, $currency) }}</td>
                            </tr>
                        @empty
                            <tr class="border-b border-line">
                                <td colspan="5" class="py-3 text-center text-content-muted">Nothing was bought on credit, paid or returned in this period.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-line-strong">
                            <td class="pt-2 pr-2 text-content-muted">@date($to)</td>
                            <td class="pt-2 pr-2 font-semibold text-content">Owed at the end</td>
                            <td class="tabular pt-2 pr-2 text-right text-content-muted">{{ Format::money($increase, true, $currency) }}</td>
                            <td class="tabular pt-2 pr-2 text-right text-content-muted">{{ Format::money($decrease, true, $currency) }}</td>
                            <td class="tabular pt-2 text-right text-lg font-semibold text-content">{{ Format::money($closing, currencyCode: $currency) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <footer class="mt-6 border-t border-line pt-4 text-xs text-content-muted">
                <p>Shows only what changed the amount owed to {{ $supplier['name'] }}. A purchase paid in full on delivery is not listed; the part of a purchase paid on delivery is left out of its line. A negative figure means {{ $supplier['name'] }} holds money of yours.</p>
            </footer>
        </article>
    </div>
</x-layouts::app>
